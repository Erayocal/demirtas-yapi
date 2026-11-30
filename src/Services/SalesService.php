<?php

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Domain\Sales\InvoiceCalculator;
use App\Domain\Sales\InvoiceTotals;
use App\Domain\Support\Money;
use App\Domain\Support\Quantity;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;

/**
 * Sipariş -> İrsaliye -> Fatura -> Tahsilat.
 *
 * Kararlar (README'de de var):
 *  - Stok, malın depodan fiziksel olarak çıktığı İRSALİYE anında düşer. "Faturala" işlemi kalan miktarı
 *    önce irsaliyeleyip sonra faturaladığı için fatura kesildiğinde stok her durumda düşmüş olur
 *    ve aynı mal iki kez düşülmez.
 *  - Fatura kesildiğinde cari, fatura genel toplamı kadar borçlanır; vade = fatura tarihi + cari vade günü.
 *  - Her işlem tek transaction: yarıda kalan sipariş/fatura olmaz.
 *
 * Kayıtlar dizi (array) olarak taşınır; $by oturumdaki kullanıcı satırıdır.
 */
final class SalesService
{
    public function __construct(
        private readonly InvoiceCalculator $calc = new InvoiceCalculator(),
        private readonly RiskService $risk = new RiskService(),
    ) {}

    /**
     * @param array<int, array{product_id:int, unit?:string, qty:string|int|float, unit_price?:string|int|float|null, discount_pct?:string|int|float}> $lines
     * @param array{type:'pct'|'amount', value:string|int|float}|null $generalDiscount
     */
    public function createOrder(array $account, array $lines, array $by, int $warehouseId, ?array $generalDiscount = null,
                                ?string $clientUuid = null, string $source = 'web', ?string $note = null): array
    {
        // Aynı client_uuid ile gelen ikinci istek yeni sipariş oluşturmaz, ilkini döndürür (mobil senkron güvenliği)
        if ($clientUuid && ($existing = Db::one('SELECT * FROM orders WHERE client_uuid = ?', [$clientUuid]))) {
            return $existing;
        }
        if ($account['type'] !== 'customer') throw new SalesException('Sipariş yalnızca müşteri carisine girilebilir');
        if (!$account['is_active']) throw new SalesException('Cari pasif (kapalı hesap)');
        if ($account['sales_blocked']) throw new SalesException('Bu cariye satış BLOKELİ: ' . ($account['note'] ?: 'yönetim kararı'));
        if ($by['role'] === 'satisci' && (int) $account['salesperson_id'] !== (int) $by['id']) throw new SalesException('Bu cari size atanmamış');
        if ($lines === []) throw new SalesException('Sipariş en az bir satır içermeli');
        if (!Db::one('SELECT id FROM warehouses WHERE id = ?', [$warehouseId])) throw new SalesException('Depo bulunamadı');

        return Db::transaction(function () use ($account, $lines, $by, $warehouseId, $generalDiscount, $clientUuid, $source, $note) {
            $prepared = [];
            foreach ($lines as $l) {
                $product = Product::find((int) $l['product_id']) ?? throw new SalesException('Ürün bulunamadı');
                $unit = strtoupper((string) ($l['unit'] ?? $product['unit']));
                $conv = Product::converter($product);
                $qty = Quantity::toMilli($l['qty']);
                if ($qty <= 0) throw new SalesException("{$product['code']}: miktar pozitif olmalı");
                $base = $conv->convert($qty, $unit, $product['unit']);

                if (isset($l['unit_price']) && $l['unit_price'] !== '' && $l['unit_price'] !== null && $by['role'] !== 'satisci') {
                    $price = Money::toKurus($l['unit_price']);
                } else {
                    if ($product['sale_price'] === null) throw new SalesException("{$product['code']} ürününün satış fiyatı tanımlı değil");
                    // Liste fiyatı temel birim başınadır; girilen birime çevrilir (1 TON = 1000 × kg fiyatı)
                    $price = $this->priceForUnit($product, $unit);
                }
                $prepared[] = [
                    'product_id' => (int) $product['id'], 'unit' => $unit, 'qty' => $qty, 'base_qty' => $base,
                    'unit_price' => $price, 'discount_bp' => InvoiceCalculator::pctToBasisPoints($l['discount_pct'] ?? 0),
                    'vat_rate' => (int) $product['vat_rate'],
                ];
            }

            $totals = $this->totalsFor($prepared, $generalDiscount);
            $reason = $this->risk->approvalReason($account, $totals->grandTotal());

            $id = Db::insert('orders', [
                'number' => DocumentNumber::formatted('order', 'SIP', (int) substr(Db::today(), 0, 4)),
                'client_uuid' => $clientUuid ?? uuid4(),
                'account_id' => (int) $account['id'],
                'salesperson_id' => $account['salesperson_id'] ?? ($by['role'] === 'satisci' ? (int) $by['id'] : null),
                'warehouse_id' => $warehouseId, 'order_date' => Db::today(),
                'status' => $reason ? 'pending_approval' : 'approved', 'approval_reason' => $reason,
                'general_discount_type' => $generalDiscount['type'] ?? null,
                'general_discount_value' => (string) ($generalDiscount['value'] ?? 0),
                'total' => $totals->grandTotal(), 'source' => $source, 'note' => $note,
            ]);
            foreach ($prepared as $p) Db::insert('order_lines', $p + ['order_id' => $id]);
            return Order::find($id);
        });
    }

    public function approve(array $order, array $by, bool $approve = true): array
    {
        if ($order['status'] !== 'pending_approval') throw new SalesException('Sipariş onay beklemiyor');
        $order = Db::update('orders', (int) $order['id'], [
            'status' => $approve ? 'approved' : 'rejected', 'approved_by' => (int) $by['id'], 'approved_at' => Db::now(),
        ]);
        Audit::record($approve ? 'approved' : 'rejected', 'orders', (int) $order['id'], null, ['sipariş' => $order['number']]);
        return $order;
    }

    /**
     * Kısmi sevk. $quantities: order_line_id => sevk miktarı (siparişteki birimde).
     */
    public function dispatch(array $order, array $quantities, array $by, ?int $warehouseId = null): array
    {
        if (!Order::isShippable($order)) {
            throw new SalesException('Sipariş sevke uygun değil (durum: ' . (Order::STATUSES[$order['status']] ?? $order['status']) . ')');
        }
        $warehouseId ??= (int) $order['warehouse_id'];

        return Db::transaction(function () use ($order, $quantities, $by, $warehouseId) {
            $order = Order::find((int) $order['id'], true);       // aynı siparişin eşzamanlı sevkine karşı satır kilidi
            if (!Order::isShippable($order)) throw new SalesException('Sipariş sevke uygun değil');
            $number = DocumentNumber::formatted('dispatch', 'IRS', (int) substr(Db::today(), 0, 4));
            $dispatchId = Db::insert('dispatches', [
                'number' => $number, 'order_id' => (int) $order['id'], 'warehouse_id' => $warehouseId,
                'dispatched_at' => Db::now(), 'user_id' => (int) $by['id'],
            ]);
            $any = false;
            foreach ($quantities as $lineId => $qty) {
                if ((float) str_replace(',', '.', (string) $qty) <= 0) continue;
                $line = Db::one('SELECT * FROM order_lines WHERE id = ? AND order_id = ? FOR UPDATE', [(int) $lineId, (int) $order['id']])
                    ?? throw new SalesException('Sipariş satırı bulunamadı');
                $product = Product::find((int) $line['product_id']);
                $base = Product::converter($product)->convert(Quantity::toMilli($qty), $line['unit'], $product['unit']);
                if ($base > Order::remaining($line)) {
                    throw new SalesException("{$product['code']}: sevk miktarı kalan sipariş miktarını aşıyor");
                }
                $available = Product::stock((int) $product['id'], $warehouseId);
                if ($base > $available) {
                    throw new SalesException("{$product['code']}: depoda yeterli stok yok (mevcut " . Quantity::fromMilli($available) . " {$product['unit']})");
                }
                Db::insert('dispatch_lines', ['dispatch_id' => $dispatchId, 'order_line_id' => (int) $line['id'], 'base_qty' => $base]);
                Db::run('UPDATE order_lines SET shipped_base_qty = shipped_base_qty + ? WHERE id = ?', [$base, (int) $line['id']]);
                Db::insert('stock_movements', [
                    'product_id' => (int) $product['id'], 'warehouse_id' => $warehouseId, 'qty' => -$base, 'type' => 'sale',
                    'moved_at' => Db::now(), 'document_type' => 'dispatch', 'document_id' => $dispatchId,
                    'note' => "{$order['number']} / $number", 'user_id' => (int) $by['id'],
                ]);
                $any = true;
            }
            if (!$any) throw new SalesException('Sevk edilecek miktar girilmedi');

            $left = Db::int('SELECT COALESCE(SUM(base_qty - shipped_base_qty), 0) FROM order_lines WHERE order_id = ?', [(int) $order['id']]);
            Db::update('orders', (int) $order['id'], ['status' => $left === 0 ? 'shipped' : 'partially_shipped']);
            return Db::find('dispatches', $dispatchId);
        });
    }

    /** Siparişin faturalanmamış tüm irsaliyelerini tek faturada toplar. */
    public function invoiceOrder(array $order, array $by, ?string $issueDate = null): array
    {
        return Db::transaction(function () use ($order, $by, $issueDate) {
            $order = Order::find((int) $order['id'], true);
            $account = Db::find('accounts', (int) $order['account_id']);
            $dispatchIds = array_map('intval', array_column(
                Db::all('SELECT id FROM dispatches WHERE order_id = ? AND invoice_id IS NULL FOR UPDATE', [(int) $order['id']]), 'id'));
            if (!$dispatchIds) throw new SalesException('Faturalanacak irsaliye yok');

            $baseByLine = [];
            foreach (Db::all('SELECT order_line_id, base_qty FROM dispatch_lines WHERE dispatch_id IN (' . Db::marks($dispatchIds) . ')', $dispatchIds) as $dl) {
                $baseByLine[$dl['order_line_id']] = ($baseByLine[$dl['order_line_id']] ?? 0) + (int) $dl['base_qty'];
            }

            $orderLines = Db::all('SELECT * FROM order_lines WHERE order_id = ? ORDER BY id', [(int) $order['id']]);
            $rows = [];
            foreach ($orderLines as $line) {
                if (!isset($baseByLine[$line['id']])) continue;
                $p = Product::find((int) $line['product_id']);
                $qty = Product::converter($p)->convert($baseByLine[$line['id']], $p['unit'], $line['unit']);
                $rows[$line['id']] = [
                    'product_id' => (int) $p['id'], 'unit' => $line['unit'], 'qty' => $qty, 'base_qty' => $baseByLine[$line['id']],
                    'unit_price' => (int) $line['unit_price'], 'discount_bp' => (int) $line['discount_bp'], 'vat_rate' => (int) $line['vat_rate'],
                    'unit_cost' => $p['cost_price'] === null ? null : $this->costForUnit($p, $line['unit']),
                ];
            }

            $general = $this->generalDiscountFor($order, $orderLines, $rows);
            $totals = $this->totalsFor(array_values($rows), $general);

            $date = $issueDate ?? Db::today();
            $due = date('Y-m-d', strtotime($date . ' +' . (int) $account['payment_term_days'] . ' days'));
            $invoiceId = Db::insert('invoices', [
                'number' => DocumentNumber::invoice((int) substr($date, 0, 4)),
                'uuid' => uuid4(), 'direction' => 'sales', 'account_id' => (int) $order['account_id'],
                'issue_date' => $date, 'due_date' => $due, 'currency' => 'TRY',
                'gross_total' => $totals->gross(), 'line_discount_total' => $totals->lineDiscounts(),
                'general_discount_total' => $totals->generalDiscount, 'tax_base_total' => $totals->taxBase(),
                'vat_total' => $totals->vat(), 'grand_total' => $totals->grandTotal(),
                'vat_breakdown' => json_encode($totals->byVatRate), 'user_id' => (int) $by['id'],
            ]);
            $lineTotals = array_values($totals->lines);
            $i = 0;
            foreach ($rows as $r) {
                $t = $lineTotals[$i++];
                Db::insert('invoice_lines', [
                    'invoice_id' => $invoiceId, 'product_id' => $r['product_id'], 'unit' => $r['unit'], 'qty' => $r['qty'],
                    'unit_price' => $r['unit_price'], 'discount_bp' => $r['discount_bp'], 'vat_rate' => $r['vat_rate'],
                    'gross' => $t->gross, 'line_discount' => $t->lineDiscount, 'general_discount_share' => $t->generalDiscountShare,
                    'tax_base' => $t->taxBase, 'vat' => $t->vat, 'unit_cost' => $r['unit_cost'],
                ]);
            }
            Db::run('UPDATE dispatches SET invoice_id = ?, updated_at = ? WHERE id IN (' . Db::marks($dispatchIds) . ')',
                [$invoiceId, Db::now(), ...$dispatchIds]);
            if ($order['general_discount_type'] === 'amount') {
                Db::run('UPDATE orders SET general_discount_applied = general_discount_applied + ? WHERE id = ?',
                    [$totals->generalDiscount, (int) $order['id']]);
            }
            $invoice = Db::find('invoices', $invoiceId);
            Db::insert('account_transactions', [
                'account_id' => (int) $order['account_id'], 'date' => $date, 'due_date' => $due, 'type' => 'sales_invoice',
                'document_type' => 'invoice', 'document_id' => $invoiceId,
                'description' => "Satış faturası {$invoice['number']}", 'debit' => (int) $invoice['grand_total'], 'credit' => 0,
                'user_id' => (int) $by['id'],
            ]);
            return $invoice;
        });
    }

    /** Kalan tüm miktarı sevk edip faturalar (irsaliyeli fatura). */
    public function shipAllAndInvoice(array $order, array $by): array
    {
        return Db::transaction(function () use ($order, $by) {
            $remaining = [];
            foreach (Db::all('SELECT * FROM order_lines WHERE order_id = ?', [(int) $order['id']]) as $l) {
                $rem = Order::remaining($l);
                if ($rem <= 0) continue;
                $p = Product::find((int) $l['product_id']);
                $remaining[$l['id']] = Quantity::fromMilli(Product::converter($p)->convert($rem, $p['unit'], $l['unit']));
            }
            if ($remaining) $this->dispatch($order, $remaining, $by);
            return $this->invoiceOrder($order, $by);
        });
    }

    /**
     * Tahsilat. $data: method, amount (TL), date, cheque_due_date?, cheque_bank?, cheque_number?, description?
     */
    public function receivePayment(array $account, array $data, array $by): array
    {
        if (!array_key_exists($data['method'] ?? '', Payment::METHODS)) throw new SalesException('Geçersiz ödeme türü');
        $amount = Money::toKurus($data['amount']);
        if ($amount <= 0) throw new SalesException('Tutar pozitif olmalı');
        if ($data['method'] === 'cheque' && empty($data['cheque_due_date'])) throw new SalesException('Çek vadesi zorunlu');

        return Db::transaction(function () use ($account, $data, $amount, $by) {
            $date = $data['date'] ?? Db::today();
            $isCheque = $data['method'] === 'cheque';
            $number = DocumentNumber::formatted('payment', 'THS', (int) substr($date, 0, 4));
            $id = Db::insert('payments', [
                'number' => $number, 'account_id' => (int) $account['id'], 'direction' => 'in', 'method' => $data['method'],
                'date' => $date, 'amount' => $amount, 'currency' => 'TRY',
                'cheque_due_date' => $isCheque ? $data['cheque_due_date'] : null,
                'cheque_bank' => $isCheque ? ($data['cheque_bank'] ?? null) : null,
                'cheque_number' => $isCheque ? ($data['cheque_number'] ?? null) : null,
                'cheque_status' => $isCheque ? 'portfolio' : null,
                'description' => $data['description'] ?? null, 'user_id' => (int) $by['id'],
            ]);
            Db::insert('account_transactions', [
                'account_id' => (int) $account['id'], 'date' => $date, 'due_date' => $isCheque ? $data['cheque_due_date'] : $date,
                'type' => 'payment', 'document_type' => 'payment', 'document_id' => $id,
                'description' => Payment::METHODS[$data['method']] . " tahsilat $number"
                    . ($isCheque ? " (çek vade {$data['cheque_due_date']})" : ''),
                'debit' => 0, 'credit' => $amount, 'user_id' => (int) $by['id'],
            ]);
            return Db::find('payments', $id);
        });
    }

    /** Çek vadesinde tahsil edildi / karşılıksız çıktı. Karşılıksız çek cariyi tekrar borçlandırır. */
    public function settleCheque(array $payment, bool $collected, array $by): array
    {
        return Db::transaction(function () use ($payment, $collected, $by) {
            $payment = Db::find('payments', (int) $payment['id'], true);
            if ($payment['method'] !== 'cheque' || $payment['cheque_status'] !== 'portfolio') throw new SalesException('Portföyde çek değil');
            $payment = Db::update('payments', (int) $payment['id'], ['cheque_status' => $collected ? 'collected' : 'bounced']);
            if (!$collected) {
                Db::insert('account_transactions', [
                    'account_id' => (int) $payment['account_id'], 'date' => Db::today(), 'due_date' => Db::today(),
                    'type' => 'cheque_bounced', 'document_type' => 'payment', 'document_id' => (int) $payment['id'],
                    'description' => "Karşılıksız çek {$payment['cheque_number']} ({$payment['number']})",
                    'debit' => (int) $payment['amount'], 'credit' => 0, 'user_id' => (int) $by['id'],
                ]);
            }
            return $payment;
        });
    }

    // ------------------------------------------------------------------

    public function priceForUnit(array $p, string $unit): int
    {
        // fiyat(birim) = fiyat(temel) × (1 birim kaç temel birim)
        $perBaseMilli = Product::converter($p)->convert(Quantity::SCALE, $unit, $p['unit']);
        return Money::divRound((int) $p['sale_price'] * $perBaseMilli, Quantity::SCALE);
    }

    private function costForUnit(array $p, string $unit): int
    {
        $perBaseMilli = Product::converter($p)->convert(Quantity::SCALE, $unit, $p['unit']);
        return Money::divRound((int) $p['cost_price'] * $perBaseMilli, Quantity::SCALE);
    }

    /** @param array<int, array{qty:int, unit_price:int, discount_bp:int, vat_rate:int}> $rows */
    public function totalsFor(array $rows, ?array $generalDiscount): InvoiceTotals
    {
        return $this->calc->calculate(array_map(fn ($r) => [
            'qty' => Quantity::fromMilli((int) $r['qty']), 'unit_price' => Money::toTl((int) $r['unit_price']),
            'discount_pct' => (int) $r['discount_bp'] / 100, 'vat_rate' => (int) $r['vat_rate'],
        ], array_values($rows)), $generalDiscount);
    }

    /**
     * Kısmi faturada genel iskonto:
     *  - yüzde ise her faturaya aynı yüzde uygulanır;
     *  - tutar ise faturalanan kısmın sipariş net tutarına oranı kadar dağıtılır; siparişi
     *    tamamlayan son fatura kalan kuruşları alır, toplamda iskonto birebir tutar.
     */
    private function generalDiscountFor(array $order, array $orderLines, array $rows): ?array
    {
        if (!$order['general_discount_type'] || (float) $order['general_discount_value'] == 0) return null;
        if ($order['general_discount_type'] === 'pct') return ['type' => 'pct', 'value' => $order['general_discount_value']];

        $total = Money::toKurus($order['general_discount_value']);
        $left = $total - (int) $order['general_discount_applied'];
        $orderNet = $this->totalsFor($orderLines, null)->taxBase();
        $invoiceNet = $this->totalsFor($rows, null)->taxBase();
        $fullyShipped = array_reduce($orderLines, fn ($c, $l) => $c && Order::remaining($l) === 0, true);
        // Bu fatura siparişin faturalanmamış tüm irsaliyelerini kapsar; sipariş tamamen sevk edildiyse son faturadır
        $share = $fullyShipped ? $left : min($left, Money::divRound($total * $invoiceNet, max(1, $orderNet)));
        return ['type' => 'amount', 'value' => Money::toTl(max(0, min($share, $invoiceNet)))];
    }
}
