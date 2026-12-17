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
            $meta = [];
            foreach ($lines as $l) {
                $product = Product::find((int) $l['product_id']) ?? throw new SalesException('Ürün bulunamadı');
                if (!$product['is_active']) throw new SalesException("{$product['code']}: ürün satışa kapalı");
                $unit = mb_strtoupper((string) ($l['unit'] ?? $product['unit']));
                if (!in_array($unit, Product::sellableUnits($product), true)) {
                    throw new SalesException("{$product['code']}: '$unit' bu ürünün birimi değil (" . implode(', ', Product::sellableUnits($product)) . ')');
                }
                $conv = Product::converter($product);
                $qty = Quantity::toMilli($l['qty']);
                if ($qty <= 0) throw new SalesException("{$product['code']}: miktar pozitif olmalı");
                if ($qty > Product::MAX_QTY_MILLI) throw new SalesException("{$product['code']}: miktar çok büyük");
                $base = $conv->convert($qty, $unit, $product['unit']);
                if ($base <= 0) throw new SalesException("{$product['code']}: miktar temel birimde sıfıra yuvarlanıyor");
                Product::assertWholeQuantity($product, $unit, $qty, $base);

                $listPrice = $product['sale_price'] === null ? null : $this->priceForUnit($product, $unit);
                if (isset($l['unit_price']) && $l['unit_price'] !== '' && $l['unit_price'] !== null && $by['role'] !== 'satisci') {
                    $price = Money::toKurus($l['unit_price']);
                } else {
                    if ($listPrice === null) throw new SalesException("{$product['code']} ürününün satış fiyatı tanımlı değil");
                    // Liste fiyatı temel birim başınadır; girilen birime çevrilir (1 TON = 1000 × kg fiyatı)
                    $price = $listPrice;
                }
                if ($price <= 0) throw new SalesException("{$product['code']}: birim fiyat sıfır olamaz (bedelsiz satış yapılamaz)");
                if ($price > Product::MAX_PRICE_KURUS) throw new SalesException("{$product['code']}: birim fiyat çok büyük");
                $bp = InvoiceCalculator::pctToBasisPoints($l['discount_pct'] ?? 0);
                if ($bp < 0 || $bp >= 10000) throw new SalesException("{$product['code']}: satır iskontosu %0 ile %99,99 arasında olmalı");
                $prepared[] = [
                    'product_id' => (int) $product['id'], 'unit' => $unit, 'qty' => $qty, 'base_qty' => $base,
                    'unit_price' => $price, 'discount_bp' => $bp, 'vat_rate' => (int) $product['vat_rate'],
                ];
                $meta[] = ['product' => $product, 'list_price' => $listPrice ?? $price,
                    'cost' => $product['cost_price'] === null ? null : $this->costForUnit($product, $unit)];
            }
            if ($generalDiscount !== null) {
                $gv = (float) str_replace(',', '.', (string) $generalDiscount['value']);
                if ($gv < 0 || ($generalDiscount['type'] === 'pct' && $gv >= 100)) {
                    throw new SalesException('Genel iskonto %0 ile %99,99 arasında olmalı');
                }
            }

            try {
                $totals = $this->totalsFor($prepared, $generalDiscount);
            } catch (\InvalidArgumentException $e) {
                throw new SalesException('Genel iskonto satır toplamından büyük olamaz');
            }
            if ($totals->taxBase() <= 0 || $totals->grandTotal() <= 0) {
                throw new SalesException('Sipariş tutarı sıfır olamaz: iskontolar fiyatın tamamını sıfırlıyor (bedelsiz satış yapılamaz)');
            }
            foreach (array_values($totals->lines) as $i => $t) {
                if ($t->taxBase <= 0) throw new SalesException("{$meta[$i]['product']['code']}: iskonto sonrası satır tutarı sıfır olamaz");
            }
            $reasons = array_filter([
                $this->risk->approvalReason($account, $totals->grandTotal()),
                ...($by['role'] === 'patron' ? [] : $this->pricingReasons($prepared, $meta, $totals, $by['role'])),
            ]);
            $reason = $reasons ? mb_substr(implode(' · ', $reasons), 0, 255) : null;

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
        if ($approve) {
            $account = Db::find('accounts', (int) $order['account_id']);
            if (!$account['is_active'] || $account['sales_blocked']) throw new SalesException('Cari pasif veya satışa bloke; sipariş onaylanamaz');
        }
        $order = Db::update('orders', (int) $order['id'], [
            'status' => $approve ? 'approved' : 'rejected', 'approved_by' => (int) $by['id'], 'approved_at' => Db::now(),
        ]);
        Audit::record($approve ? 'approved' : 'rejected', 'orders', (int) $order['id'], null, ['sipariş' => $order['number']]);
        return $order;
    }

    /**
     * Siparişin sevk edilmemiş kısmını iptal eder. Hiç sevk yoksa sipariş "İptal", kısmi sevk varsa "Kapatıldı":
     * sevk edilen kısım (ve faturası) olduğu gibi kalır; kalan miktar riskten ve sevk listesinden düşer.
     */
    public function cancel(array $order, array $by, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) throw new SalesException('İptal gerekçesi yazın');
        return Db::transaction(function () use ($order, $by, $reason) {
            $order = Order::find((int) $order['id'], true);
            if (!in_array($order['status'], ['pending_approval', 'approved', 'partially_shipped'], true)) {
                throw new SalesException('Bu sipariş iptal edilemez (durum: ' . (Order::STATUSES[$order['status']] ?? $order['status']) . ')');
            }
            $shipped = Db::int('SELECT COALESCE(SUM(shipped_base_qty), 0) FROM order_lines WHERE order_id = ?', [(int) $order['id']]);
            $status = $shipped > 0 ? 'closed' : 'cancelled';
            $updated = Db::update('orders', (int) $order['id'], [
                'status' => $status, 'note' => trim(($order['note'] ?? '') . "\n[İptal: $reason — {$by['name']}, " . Db::today() . ']'),
            ]);
            Audit::record('cancelled', 'orders', (int) $order['id'], ['durum' => $order['status']], ['durum' => $status, 'gerekçe' => $reason]);
            return $updated;
        });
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
        if (!Db::one('SELECT id FROM warehouses WHERE id = ?', [$warehouseId])) throw new SalesException('Depo bulunamadı');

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
                // Farklı siparişlerden aynı ürünün eşzamanlı sevkinde stok iki kez satılmasın: ürün satırı kilitlenir
                $product = Db::find('products', (int) $line['product_id'], true);
                $qtyMilli = Quantity::toMilli($qty);
                $base = Product::converter($product)->convert($qtyMilli, $line['unit'], $product['unit']);
                // Kalanın tamamı sevk ediliyorsa yuvarlama artığı kalmasın (ör. KG ile girilen torba siparişi)
                if ($base !== Order::remaining($line)) Product::assertWholeQuantity($product, $line['unit'], $qtyMilli, $base);
                if ($base <= 0) throw new SalesException("{$product['code']}: sevk miktarı geçersiz");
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

    /**
     * Satış iadesi (müşteri malı geri getirdi / hatalı fatura düzeltmesi).
     * Orijinal fatura DEĞİŞMEZ; ayrı bir iade belgesi oluşur:
     *  - iade edilen miktar, faturalanan miktar − daha önce iade edilenleri aşamaz
     *  - tutarlar orijinal satırdan ORANSAL alınır (satır + genel iskonto ve KDV dahil); satırın kalanının tamamı
     *    iade ediliyorsa kalan kuruşların hepsi alınır, böylece tam iade orijinal faturayı kuruşu kuruşuna sıfırlar
     *  - mal seçilen depoya stok girişi olarak döner (hareket tipi "return")
     *  - cari, iade toplamı kadar ALACAKLANIR
     * Belge (VUK / KDV Genel Uygulama Tebliği): iadeyi vergi mükellefi müşteri yapıyorsa iade faturasını MÜŞTERİ düzenler,
     * biz numarasını kaydederiz ($docType = 'invoice'). Mükellef olmayan kişiden iade alınırsa GİDER PUSULASINI biz düzenleriz
     * ($docType = 'expense_slip'; numara sistemden, yazdırılabilir PDF). Satıcının "iade e-Faturası" kesmesi doğru olmaz.
     * @param array<int, string|int|float> $quantities invoice_line_id => iade miktarı (fatura satırındaki birimde)
     */
    public function returnInvoice(array $invoice, array $quantities, int $warehouseId, array $by, string $reason,
                                  string $docType = 'expense_slip', ?string $docNo = null): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) throw new SalesException('İade gerekçesi yazın');
        if (!in_array($docType, ['invoice', 'expense_slip'], true)) throw new SalesException('İade belgesi türü geçersiz');
        $docNo = trim((string) $docNo);
        if ($docType === 'invoice' && ($docNo === '' || mb_strlen($docNo) > 50)) throw new SalesException('Müşterinin düzenlediği iade faturasının numarasını yazın');
        if (($invoice['direction'] ?? '') !== 'sales' || $invoice['status'] !== 'issued') throw new SalesException('Yalnızca kesilmiş satış faturası iade alınabilir');
        if (!Db::one('SELECT id FROM warehouses WHERE id = ?', [$warehouseId])) throw new SalesException('Depo bulunamadı');

        return Db::transaction(function () use ($invoice, $quantities, $warehouseId, $by, $reason, $docType, $docNo) {
            Db::find('invoices', (int) $invoice['id'], true);            // aynı faturanın eşzamanlı iadesine karşı kilit
            $date = Db::today();
            if ($docType === 'invoice' && Db::value("SELECT id FROM invoices WHERE direction = 'return' AND account_id = ? AND return_document_type = 'invoice' AND return_document_no = ?",
                [(int) $invoice['account_id'], $docNo])) {
                throw new SalesException("$docNo numaralı iade faturası bu cariye zaten işlenmiş");
            }
            $number = DocumentNumber::formatted('sales_return', 'IAD', (int) substr($date, 0, 4));
            if ($docType === 'expense_slip') $docNo = DocumentNumber::formatted('expense_slip', 'GPS', (int) substr($date, 0, 4));
            $rows = [];
            foreach ($quantities as $lineId => $qty) {
                $qty = trim(str_replace(',', '.', (string) $qty));
                if ($qty === '' || (float) $qty <= 0) continue;
                $line = Db::one('SELECT * FROM invoice_lines WHERE id = ? AND invoice_id = ?', [(int) $lineId, (int) $invoice['id']])
                    ?? throw new SalesException('Fatura satırı bulunamadı');
                $product = Db::find('products', (int) $line['product_id'], true);
                $prev = Db::one('SELECT COALESCE(SUM(qty), 0) AS qty, COALESCE(SUM(tax_base), 0) AS base, COALESCE(SUM(vat), 0) AS vat,
                    COALESCE(SUM(gross), 0) AS gross, COALESCE(SUM(line_discount), 0) AS ld, COALESCE(SUM(general_discount_share), 0) AS gd
                    FROM invoice_lines WHERE return_of_line_id = ?', [(int) $line['id']]);
                $left = (int) $line['qty'] - (int) $prev['qty'];
                $rq = Quantity::toMilli($qty);
                if ($rq > $left) throw new SalesException("{$product['code']}: iade miktarı faturadaki kalan miktarı (" . Quantity::fromMilli($left) . " {$line['unit']}) aşıyor");
                $base = Product::converter($product)->convert($rq, $line['unit'], $product['unit']);
                if ($base <= 0) throw new SalesException("{$product['code']}: iade miktarı geçersiz");
                if ($rq !== $left) Product::assertWholeQuantity($product, $line['unit'], $rq, $base);
                $full = $rq === $left;
                $part = fn (string $col, string $prevCol) => $full
                    ? (int) $line[$col] - (int) $prev[$prevCol]
                    : Money::divRound((int) $line[$col] * $rq, (int) $line['qty']);
                $rows[] = ['line' => $line, 'product' => $product, 'qty' => $rq, 'base_qty' => $base,
                    'gross' => $part('gross', 'gross'), 'line_discount' => $part('line_discount', 'ld'),
                    'general_discount_share' => $part('general_discount_share', 'gd'), 'tax_base' => $part('tax_base', 'base'), 'vat' => $part('vat', 'vat')];
            }
            if (!$rows) throw new SalesException('İade edilecek miktar girilmedi');

            $sum = fn (string $k) => array_sum(array_column($rows, $k));
            $byRate = [];
            foreach ($rows as $r) {
                $rate = (int) $r['line']['vat_rate'];
                $byRate[$rate] ??= ['base' => 0, 'vat' => 0];
                $byRate[$rate]['base'] += $r['tax_base'];
                $byRate[$rate]['vat'] += $r['vat'];
            }
            ksort($byRate);
            $grand = $sum('tax_base') + $sum('vat');
            $returnId = Db::insert('invoices', [
                'number' => $number, 'uuid' => uuid4(), 'direction' => 'return', 'account_id' => (int) $invoice['account_id'],
                'issue_date' => $date, 'due_date' => $date, 'currency' => 'TRY',
                'gross_total' => $sum('gross'), 'line_discount_total' => $sum('line_discount'), 'general_discount_total' => $sum('general_discount_share'),
                'tax_base_total' => $sum('tax_base'), 'vat_total' => $sum('vat'), 'grand_total' => $grand,
                'vat_breakdown' => json_encode($byRate), 'return_of_id' => (int) $invoice['id'], 'return_reason' => mb_substr($reason, 0, 255),
                'return_document_type' => $docType, 'return_document_no' => $docNo,
                'user_id' => (int) $by['id'],
            ]);
            foreach ($rows as $r) {
                $l = $r['line'];
                Db::insert('invoice_lines', [
                    'invoice_id' => $returnId, 'product_id' => (int) $l['product_id'], 'unit' => $l['unit'], 'qty' => $r['qty'],
                    'unit_price' => (int) $l['unit_price'], 'discount_bp' => (int) $l['discount_bp'], 'vat_rate' => (int) $l['vat_rate'],
                    'gross' => $r['gross'], 'line_discount' => $r['line_discount'], 'general_discount_share' => $r['general_discount_share'],
                    'tax_base' => $r['tax_base'], 'vat' => $r['vat'], 'unit_cost' => $l['unit_cost'], 'return_of_line_id' => (int) $l['id'],
                ]);
                Db::insert('stock_movements', [
                    'product_id' => (int) $l['product_id'], 'warehouse_id' => $warehouseId, 'qty' => $r['base_qty'], 'type' => 'return',
                    'moved_at' => Db::now(), 'document_type' => 'return', 'document_id' => $returnId,
                    'note' => "İade $number ({$invoice['number']})", 'user_id' => (int) $by['id'],
                ]);
            }
            Db::insert('account_transactions', [
                'account_id' => (int) $invoice['account_id'], 'date' => $date, 'due_date' => $date, 'type' => 'sales_return',
                'document_type' => 'invoice', 'document_id' => $returnId,
                'description' => "Satış iadesi $number (fatura {$invoice['number']}; " . ($docType === 'invoice' ? "müşterinin iade faturası $docNo" : "gider pusulası $docNo") . '): ' . mb_substr($reason, 0, 80),
                'debit' => 0, 'credit' => $grand, 'user_id' => (int) $by['id'],
            ]);
            return Db::find('invoices', $returnId);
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
        // Mobil: aynı client_uuid ikinci kez gelirse yeni tahsilat açılmaz (bağlantı kopup tekrar denendiğinde çift kayıt olmaz)
        if (!empty($data['client_uuid']) && ($existing = Db::one('SELECT * FROM payments WHERE client_uuid = ?', [$data['client_uuid']]))) {
            return $existing + ['_duplicate' => true];
        }
        if (!array_key_exists($data['method'] ?? '', Payment::METHODS)) throw new SalesException('Geçersiz ödeme türü');
        if ($account['type'] !== 'customer') throw new SalesException('Tahsilat yalnızca müşteri carisinden alınır (tedarikçiye ödeme ayrı işlemdir)');
        if ($account['currency'] !== 'TRY') throw new SalesException('Dövizli cariye TL tahsilat girilemez');
        $amount = Money::toKurus($data['amount']);
        if ($amount <= 0) throw new SalesException('Tutar pozitif olmalı');
        if ($amount > Product::MAX_PRICE_KURUS) throw new SalesException('Tutar çok büyük, lütfen kontrol edin');
        $date = $data['date'] ?? Db::today();
        if ($date > Db::today()) throw new SalesException('Tahsilat tarihi bugünden sonra olamaz');
        if ($data['method'] === 'cheque') {
            if (empty($data['cheque_due_date'])) throw new SalesException('Çek vadesi zorunlu');
            if ($data['cheque_due_date'] < $date) throw new SalesException('Çek vadesi tahsilat tarihinden önce olamaz');
            if ($data['cheque_due_date'] > date('Y-m-d', strtotime("$date +2 years"))) throw new SalesException('Çek vadesi 2 yıldan uzun olamaz, lütfen kontrol edin');
            if (!empty($data['cheque_number']) && Db::value("SELECT id FROM payments WHERE method = 'cheque' AND cheque_number = ?
                    AND COALESCE(cheque_bank, '') = ? AND cheque_status <> 'bounced'", [$data['cheque_number'], (string) ($data['cheque_bank'] ?? '')])) {
                throw new SalesException("Bu çek ({$data['cheque_bank']} / {$data['cheque_number']}) zaten portföye girilmiş");
            }
        }

        return Db::transaction(function () use ($account, $data, $amount, $by) {
            $date = $data['date'] ?? Db::today();
            $isCheque = $data['method'] === 'cheque';
            $number = DocumentNumber::formatted('payment', 'THS', (int) substr($date, 0, 4));
            $id = Db::insert('payments', [
                'client_uuid' => $data['client_uuid'] ?? null,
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

    /** Rol bazında onaysız verilebilecek en yüksek toplam iskonto (baz puan). Patron sınırsız (yine de %100 olamaz). */
    public static function discountLimitBp(string $role): ?int
    {
        return match ($role) {
            'satisci' => InvoiceCalculator::pctToBasisPoints((string) \App\Core\Config::get('MAX_DISCOUNT_SATISCI', '10')),
            'muhasebe' => InvoiceCalculator::pctToBasisPoints((string) \App\Core\Config::get('MAX_DISCOUNT_MUHASEBE', '20')),
            default => null,
        };
    }

    /**
     * Fiyatlama kontrolleri (sipariş kaydedilir ama patron onayına düşer):
     *  - liste fiyatına göre toplam indirim (satır iskontosu + genel iskonto + elle düşürülen fiyat) rol sınırını aşıyorsa
     *  - herhangi bir satır, iskontolar düşüldükten sonra maliyetin altına iniyorsa
     * @return string[]
     */
    private function pricingReasons(array $prepared, array $meta, InvoiceTotals $totals, string $role): array
    {
        $reasons = [];
        $listGross = 0;
        foreach ($prepared as $i => $p) $listGross += Money::divRound($p['qty'] * $meta[$i]['list_price'], Quantity::SCALE);
        $limit = self::discountLimitBp($role);
        if ($limit !== null && $listGross > 0) {
            $effective = Money::divRound(($listGross - $totals->taxBase()) * 10000, $listGross);
            if ($effective > $limit) {
                $reasons[] = sprintf('Liste fiyatına göre toplam indirim %%%s, %s sınırı %%%s',
                    number_format($effective / 100, 2, ',', '.'), \App\Support\Permissions::ROLES[$role] ?? $role, number_format($limit / 100, 2, ',', '.'));
            }
        }
        $below = [];
        foreach (array_values($totals->lines) as $i => $t) {
            if ($meta[$i]['cost'] === null) continue;
            $costTotal = Money::divRound($prepared[$i]['qty'] * $meta[$i]['cost'], Quantity::SCALE);
            if ($t->taxBase < $costTotal) $below[] = $meta[$i]['product']['code'];
        }
        if ($below) $reasons[] = 'Maliyetin altında satış: ' . implode(', ', array_unique($below));
        return $reasons;
    }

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
