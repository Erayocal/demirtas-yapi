<?php

namespace App\Services;

use App\Domain\Sales\InvoiceCalculator;
use App\Domain\Sales\InvoiceTotals;
use App\Domain\Support\Money;
use App\Domain\Support\Quantity;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\AuditLog;
use App\Models\Dispatch;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sipariş -> İrsaliye -> Fatura -> Tahsilat.
 *
 * Kararlar (README'de de var):
 *  - Stok, malın depodan fiziksel olarak çıktığı İRSALİYE anında düşer. "Faturala" işlemi kalan miktarı
 *    önce irsaliyeleyip sonra faturaladığı için fatura kesildiğinde stok her durumda düşmüş olur
 *    ve aynı mal iki kez düşülmez.
 *  - Fatura kesildiğinde cari, fatura genel toplamı kadar borçlanır; vade = fatura tarihi + cari vade günü.
 *  - Her işlem tek transaction: yarıda kalan sipariş/fatura olmaz.
 */
final class SalesService
{
    public function __construct(
        private readonly InvoiceCalculator $calc,
        private readonly RiskService $risk,
    ) {}

    /**
     * @param array<int, array{product_id:int, unit?:string, qty:string|int|float, unit_price?:string|int|float|null, discount_pct?:string|int|float}> $lines
     * @param array{type:'pct'|'amount', value:string|int|float}|null $generalDiscount
     */
    public function createOrder(Account $account, array $lines, User $by, int $warehouseId, ?array $generalDiscount = null,
                                ?string $clientUuid = null, string $source = 'web', ?string $note = null): Order
    {
        // Aynı client_uuid ile gelen ikinci istek yeni sipariş oluşturmaz, ilkini döndürür (mobil senkron güvenliği)
        if ($clientUuid && ($existing = Order::where('client_uuid', $clientUuid)->first())) {
            return $existing;
        }
        if ($account->type !== 'customer') throw new SalesException('Sipariş yalnızca müşteri carisine girilebilir');
        if (!$account->is_active) throw new SalesException('Cari pasif (kapalı hesap)');
        if ($account->sales_blocked) throw new SalesException('Bu cariye satış BLOKELİ: ' . ($account->note ?: 'yönetim kararı'));
        if ($by->role === 'satisci' && $account->salesperson_id !== $by->id) throw new SalesException('Bu cari size atanmamış');
        if ($lines === []) throw new SalesException('Sipariş en az bir satır içermeli');

        return DB::transaction(function () use ($account, $lines, $by, $warehouseId, $generalDiscount, $clientUuid, $source, $note) {
            $prepared = [];
            foreach ($lines as $i => $l) {
                $product = Product::with('units')->findOrFail($l['product_id']);
                $unit = strtoupper($l['unit'] ?? $product->unit);
                $conv = $product->converter();
                $qty = Quantity::toMilli($l['qty']);
                $base = $conv->convert($qty, $unit, $product->unit);

                if (isset($l['unit_price']) && $l['unit_price'] !== '' && $by->role !== 'satisci') {
                    $price = Money::toKurus($l['unit_price']);
                } else {
                    if ($product->sale_price === null) throw new SalesException("{$product->code} ürününün satış fiyatı tanımlı değil");
                    // Liste fiyatı temel birim başınadır; girilen birime çevrilir (1 TON = 1000 × kg fiyatı)
                    $price = $this->priceForUnit($product, $unit);
                }
                $prepared[] = [
                    'product_id' => $product->id, 'unit' => $unit, 'qty' => $qty, 'base_qty' => $base,
                    'unit_price' => $price, 'discount_bp' => InvoiceCalculator::pctToBasisPoints($l['discount_pct'] ?? 0),
                    'vat_rate' => $product->vat_rate,
                ];
            }

            $totals = $this->totalsFor($prepared, $generalDiscount);
            $reason = $this->risk->approvalReason($account, $totals->grandTotal());

            $order = Order::create([
                'number' => DocumentNumber::formatted('order', 'SIP', (int) now()->format('Y')),
                'client_uuid' => $clientUuid ?? (string) Str::uuid(),
                'account_id' => $account->id, 'salesperson_id' => $account->salesperson_id ?? ($by->role === 'satisci' ? $by->id : null),
                'warehouse_id' => $warehouseId, 'order_date' => now()->toDateString(),
                'status' => $reason ? 'pending_approval' : 'approved', 'approval_reason' => $reason,
                'general_discount_type' => $generalDiscount['type'] ?? null,
                'general_discount_value' => $generalDiscount['value'] ?? 0,
                'total' => $totals->grandTotal(), 'source' => $source, 'note' => $note,
            ]);
            foreach ($prepared as $p) $order->lines()->create($p);
            return $order->load('lines');
        });
    }

    public function approve(Order $order, User $by, bool $approve = true): Order
    {
        if ($order->status !== 'pending_approval') throw new SalesException('Sipariş onay beklemiyor');
        $order->update([
            'status' => $approve ? 'approved' : 'rejected',
            'approved_by' => $by->id, 'approved_at' => now(),
        ]);
        AuditLog::record($approve ? 'approved' : 'rejected', $order);
        return $order;
    }

    /**
     * Kısmi sevk. $quantities: order_line_id => sevk miktarı (siparişteki birimde).
     */
    public function dispatch(Order $order, array $quantities, User $by, ?int $warehouseId = null): Dispatch
    {
        if (!$order->isShippable()) throw new SalesException('Sipariş sevke uygun değil (durum: ' . (Order::STATUSES[$order->status] ?? $order->status) . ')');
        $warehouseId ??= $order->warehouse_id;

        return DB::transaction(function () use ($order, $quantities, $by, $warehouseId) {
            $order = Order::whereKey($order->id)->lockForUpdate()->first();
            $dispatch = Dispatch::create([
                'number' => DocumentNumber::formatted('dispatch', 'IRS', (int) now()->format('Y')),
                'order_id' => $order->id, 'warehouse_id' => $warehouseId, 'dispatched_at' => now(), 'user_id' => $by->id,
            ]);
            $any = false;
            foreach ($quantities as $lineId => $qty) {
                if ((float) str_replace(',', '.', (string) $qty) <= 0) continue;
                /** @var OrderLine $line */
                $line = $order->lines()->whereKey($lineId)->firstOrFail();
                $product = Product::with('units')->find($line->product_id);
                $base = $product->converter()->convert(Quantity::toMilli($qty), $line->unit, $product->unit);
                if ($base > $line->remainingBaseQty()) {
                    throw new SalesException("{$product->code}: sevk miktarı kalan sipariş miktarını aşıyor");
                }
                $available = $product->stock($warehouseId);
                if ($base > $available) {
                    throw new SalesException("{$product->code}: depoda yeterli stok yok (mevcut " . Quantity::fromMilli($available) . " {$product->unit})");
                }
                $dl = $dispatch->lines()->create(['order_line_id' => $line->id, 'base_qty' => $base]);
                $line->increment('shipped_base_qty', $base);
                StockMovement::create([
                    'product_id' => $product->id, 'warehouse_id' => $warehouseId, 'qty' => -$base, 'type' => 'sale',
                    'moved_at' => now(), 'document_type' => Dispatch::class, 'document_id' => $dispatch->id,
                    'note' => "{$order->number} / {$dispatch->number}", 'user_id' => $by->id,
                ]);
                $any = true;
            }
            if (!$any) throw new SalesException('Sevk edilecek miktar girilmedi');

            $order->refresh()->load('lines');
            $order->update(['status' => $order->lines->every(fn ($l) => $l->remainingBaseQty() === 0) ? 'shipped' : 'partially_shipped']);
            return $dispatch->load('lines');
        });
    }

    /** Siparişin faturalanmamış tüm irsaliyelerini tek faturada toplar. */
    public function invoiceOrder(Order $order, User $by, ?string $issueDate = null): Invoice
    {
        return DB::transaction(function () use ($order, $by, $issueDate) {
            $order = Order::whereKey($order->id)->lockForUpdate()->with('lines.product.units', 'account')->first();
            $dispatches = $order->dispatches()->whereNull('invoice_id')->with('lines')->get();
            if ($dispatches->isEmpty()) throw new SalesException('Faturalanacak irsaliye yok');

            $baseByLine = [];
            foreach ($dispatches as $d) foreach ($d->lines as $dl) {
                $baseByLine[$dl->order_line_id] = ($baseByLine[$dl->order_line_id] ?? 0) + $dl->base_qty;
            }

            $rows = [];
            foreach ($order->lines as $line) {
                if (!isset($baseByLine[$line->id])) continue;
                $p = $line->product;
                $qty = $p->converter()->convert($baseByLine[$line->id], $p->unit, $line->unit);
                $rows[$line->id] = [
                    'product_id' => $p->id, 'unit' => $line->unit, 'qty' => $qty, 'base_qty' => $baseByLine[$line->id],
                    'unit_price' => $line->unit_price, 'discount_bp' => $line->discount_bp, 'vat_rate' => $line->vat_rate,
                    'unit_cost' => $p->cost_price === null ? null : $this->costForUnit($p, $line->unit),
                ];
            }

            $general = $this->generalDiscountFor($order, $rows);
            $totals = $this->totalsFor(array_values($rows), $general);

            $date = $issueDate ?? now()->toDateString();
            $due = now()->parse($date)->addDays($order->account->payment_term_days)->toDateString();
            $invoice = Invoice::create([
                'number' => DocumentNumber::invoice((int) substr($date, 0, 4)),
                'uuid' => (string) Str::uuid(), 'direction' => 'sales', 'account_id' => $order->account_id,
                'issue_date' => $date, 'due_date' => $due, 'currency' => 'TRY',
                'gross_total' => $totals->gross(), 'line_discount_total' => $totals->lineDiscounts(),
                'general_discount_total' => $totals->generalDiscount, 'tax_base_total' => $totals->taxBase(),
                'vat_total' => $totals->vat(), 'grand_total' => $totals->grandTotal(),
                'vat_breakdown' => $totals->byVatRate, 'user_id' => $by->id,
            ]);
            $i = 0;
            foreach ($rows as $r) {
                $t = array_values($totals->lines)[$i++];
                $invoice->lines()->create([
                    'product_id' => $r['product_id'], 'unit' => $r['unit'], 'qty' => $r['qty'], 'unit_price' => $r['unit_price'],
                    'discount_bp' => $r['discount_bp'], 'vat_rate' => $r['vat_rate'], 'gross' => $t->gross,
                    'line_discount' => $t->lineDiscount, 'general_discount_share' => $t->generalDiscountShare,
                    'tax_base' => $t->taxBase, 'vat' => $t->vat, 'unit_cost' => $r['unit_cost'],
                ]);
            }
            Dispatch::whereIn('id', $dispatches->pluck('id'))->update(['invoice_id' => $invoice->id]);
            if ($order->general_discount_type === 'amount') $order->increment('general_discount_applied', $totals->generalDiscount);

            AccountTransaction::create([
                'account_id' => $order->account_id, 'date' => $date, 'due_date' => $due, 'type' => 'sales_invoice',
                'document_type' => Invoice::class, 'document_id' => $invoice->id,
                'description' => "Satış faturası {$invoice->number}", 'debit' => $invoice->grand_total, 'credit' => 0,
                'user_id' => $by->id,
            ]);
            return $invoice->load('lines');
        });
    }

    /** Kalan tüm miktarı sevk edip faturalar (irsaliyeli fatura). */
    public function shipAllAndInvoice(Order $order, User $by): Invoice
    {
        $remaining = [];
        foreach ($order->lines()->with('product.units')->get() as $l) {
            if ($l->remainingBaseQty() <= 0) continue;
            $qty = $l->product->converter()->convert($l->remainingBaseQty(), $l->product->unit, $l->unit);
            $remaining[$l->id] = Quantity::fromMilli($qty);
        }
        if ($remaining) $this->dispatch($order, $remaining, $by);
        return $this->invoiceOrder($order, $by);
    }

    /**
     * Tahsilat. $data: method, amount (TL), date, cheque_due_date?, cheque_bank?, cheque_number?, description?
     */
    public function receivePayment(Account $account, array $data, User $by): Payment
    {
        if (!array_key_exists($data['method'] ?? '', Payment::METHODS)) throw new SalesException('Geçersiz ödeme türü');
        $amount = Money::toKurus($data['amount']);
        if ($amount <= 0) throw new SalesException('Tutar pozitif olmalı');
        if ($data['method'] === 'cheque' && empty($data['cheque_due_date'])) throw new SalesException('Çek vadesi zorunlu');

        return DB::transaction(function () use ($account, $data, $amount, $by) {
            $date = $data['date'] ?? now()->toDateString();
            $payment = Payment::create([
                'number' => DocumentNumber::formatted('payment', 'THS', (int) substr($date, 0, 4)),
                'account_id' => $account->id, 'direction' => 'in', 'method' => $data['method'], 'date' => $date,
                'amount' => $amount, 'currency' => 'TRY',
                'cheque_due_date' => $data['cheque_due_date'] ?? null, 'cheque_bank' => $data['cheque_bank'] ?? null,
                'cheque_number' => $data['cheque_number'] ?? null,
                'cheque_status' => $data['method'] === 'cheque' ? 'portfolio' : null,
                'description' => $data['description'] ?? null, 'user_id' => $by->id,
            ]);
            AccountTransaction::create([
                'account_id' => $account->id, 'date' => $date, 'due_date' => $data['cheque_due_date'] ?? $date,
                'type' => 'payment', 'document_type' => Payment::class, 'document_id' => $payment->id,
                'description' => Payment::METHODS[$data['method']] . " tahsilat {$payment->number}"
                    . ($data['method'] === 'cheque' ? " (çek vade {$data['cheque_due_date']})" : ''),
                'debit' => 0, 'credit' => $amount, 'user_id' => $by->id,
            ]);
            return $payment;
        });
    }

    /** Çek vadesinde tahsil edildi / karşılıksız çıktı. Karşılıksız çek cariyi tekrar borçlandırır. */
    public function settleCheque(Payment $payment, bool $collected, User $by): Payment
    {
        if ($payment->method !== 'cheque' || $payment->cheque_status !== 'portfolio') throw new SalesException('Portföyde çek değil');
        return DB::transaction(function () use ($payment, $collected, $by) {
            $payment->update(['cheque_status' => $collected ? 'collected' : 'bounced']);
            if (!$collected) {
                AccountTransaction::create([
                    'account_id' => $payment->account_id, 'date' => now()->toDateString(), 'due_date' => now()->toDateString(),
                    'type' => 'cheque_bounced', 'document_type' => Payment::class, 'document_id' => $payment->id,
                    'description' => "Karşılıksız çek {$payment->cheque_number} ({$payment->number})",
                    'debit' => $payment->amount, 'credit' => 0, 'user_id' => $by->id,
                ]);
            }
            return $payment;
        });
    }

    // ------------------------------------------------------------------

    public function priceForUnit(Product $p, string $unit): int
    {
        // fiyat(birim) = fiyat(temel) × (1 birim kaç temel birim)
        $perBaseMilli = $p->converter()->convert(Quantity::SCALE, $unit, $p->unit);   // 1 birim = ? temel (milli)
        return Money::divRound($p->sale_price * $perBaseMilli, Quantity::SCALE);
    }

    private function costForUnit(Product $p, string $unit): int
    {
        $perBaseMilli = $p->converter()->convert(Quantity::SCALE, $unit, $p->unit);
        return Money::divRound($p->cost_price * $perBaseMilli, Quantity::SCALE);
    }

    /** @param array<int, array{qty:int, unit_price:int, discount_bp:int, vat_rate:int}> $rows */
    public function totalsFor(array $rows, ?array $generalDiscount): InvoiceTotals
    {
        return $this->calc->calculate(array_map(fn ($r) => [
            'qty' => Quantity::fromMilli($r['qty']), 'unit_price' => Money::toTl($r['unit_price']),
            'discount_pct' => $r['discount_bp'] / 100, 'vat_rate' => $r['vat_rate'],
        ], $rows), $generalDiscount);
    }

    /**
     * Kısmi faturada genel iskonto:
     *  - yüzde ise her faturaya aynı yüzde uygulanır;
     *  - tutar ise faturalanan kısmın sipariş net tutarına oranı kadar dağıtılır; siparişi
     *    tamamlayan son fatura kalan kuruşları alır, toplamda iskonto birebir tutar.
     */
    private function generalDiscountFor(Order $order, array $rows): ?array
    {
        if (!$order->general_discount_type || (float) $order->general_discount_value == 0) return null;
        if ($order->general_discount_type === 'pct') return ['type' => 'pct', 'value' => $order->general_discount_value];

        $total = Money::toKurus($order->general_discount_value);
        $left = $total - $order->general_discount_applied;
        $orderNet = $this->totalsFor($order->lines->map(fn ($l) => $l->only(['qty', 'unit_price', 'discount_bp', 'vat_rate']))->all(), null)->taxBase();
        $invoiceNet = $this->totalsFor(array_values($rows), null)->taxBase();
        $fullyShipped = $order->lines->every(fn ($l) => $l->remainingBaseQty() === 0);
        // Bu fatura siparişin faturalanmamış tüm irsaliyelerini kapsar; sipariş tamamen sevk edildiyse son faturadır
        $share = $fullyShipped ? $left : min($left, Money::divRound($total * $invoiceNet, max(1, $orderNet)));
        return ['type' => 'amount', 'value' => Money::toTl(max(0, min($share, $invoiceNet)))];
    }
}
