<?php

namespace App\Services;

use App\Core\Db;
use App\Domain\Sales\InvoiceCalculator;
use App\Domain\Support\Money;
use App\Domain\Support\Quantity;
use App\Models\Account;
use App\Models\Product;

/**
 * TL alış tarafı: tedarikçi alış faturası ve tedarikçiye ödeme. (EUR tedarikçi: FxService)
 *
 *  - Alış faturası tedarikçi carisini fatura toplamı (KDV dahil) kadar ALACAKLANDIRIR; vade = fatura tarihi + tedarikçi vade günü.
 *  - Depo seçilirse mal aynı anda stoğa girer (hareket tipi "purchase", belge = fatura). Mal daha önce "Mal kabul" ile
 *    alındıysa depo seçilmez; stok iki kez artmaz.
 *  - Ürün maliyeti, iskontolar düşülmüş KDV hariç birim fiyata (temel birim başına) güncellenir (son alış fiyatı).
 *    Kârlılık geçmiş faturalarda fatura anındaki maliyeti kullandığı için geçmiş kâr değişmez.
 *  - Aynı tedarikçinin aynı fatura numarası iki kez işlenemez.
 *  - Ödeme tedarikçi carisini BORÇLANDIRIR. Borçtan fazla ödeme avans olarak kalır (uyarılır).
 */
final class PurchaseService
{
    public const PAYMENT_METHODS = ['cash' => 'Nakit', 'transfer' => 'Havale/EFT', 'card' => 'Kredi kartı', 'cheque' => 'Kendi çekimiz'];

    public function __construct(private readonly InvoiceCalculator $calc = new InvoiceCalculator()) {}

    /**
     * @param array<int, array{product_id:int, unit:string, qty:string, unit_price:string, discount_pct?:string}> $lines
     */
    public function createInvoice(array $supplier, array $lines, string $documentNo, string $date, ?int $warehouseId, array $by,
                                  ?array $generalDiscount = null): array
    {
        $this->assertTlSupplier($supplier);
        $documentNo = trim($documentNo);
        if ($documentNo === '' || mb_strlen($documentNo) > 50) throw new SalesException('Tedarikçi fatura numarası zorunlu (en fazla 50 karakter)');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > Db::today()) throw new SalesException('Fatura tarihi bugünden sonra olamaz');
        if ($date < date('Y-m-d', strtotime(Db::today() . ' -2 years'))) throw new SalesException('Fatura tarihi 2 yıldan eski olamaz, lütfen kontrol edin');
        if (!$lines) throw new SalesException('Fatura en az bir satır içermeli');
        if ($warehouseId !== null && !Db::one('SELECT id FROM warehouses WHERE id = ?', [$warehouseId])) throw new SalesException('Depo bulunamadı');

        return Db::transaction(function () use ($supplier, $lines, $documentNo, $date, $warehouseId, $by, $generalDiscount) {
            Db::find('accounts', (int) $supplier['id'], true);
            if (Db::value("SELECT id FROM invoices WHERE direction = 'purchase' AND account_id = ? AND supplier_document_no = ?", [(int) $supplier['id'], $documentNo])) {
                throw new SalesException("$documentNo numaralı fatura bu tedarikçiye zaten işlenmiş");
            }
            $rows = [];
            foreach (array_values($lines) as $i => $l) {
                $n = $i + 1;
                $product = Db::find('products', (int) ($l['product_id'] ?? 0), true);
                if (!$product || $product['deleted_at'] !== null) throw new SalesException("$n. satır: ürün bulunamadı");
                $unit = mb_strtoupper(trim((string) ($l['unit'] ?? '')));
                if ($unit === '') $unit = $product['unit'];                      // boş birim = ürünün temel birimi
                if (!in_array($unit, Product::sellableUnits($product), true)) throw new SalesException("{$product['code']}: '$unit' bu ürünün birimi değil");
                $qtyStr = str_replace(',', '.', trim((string) ($l['qty'] ?? '')));
                if (!preg_match('/^\d{1,7}(\.\d{1,3})?$/', $qtyStr)) throw new SalesException("{$product['code']}: miktar geçersiz");
                $qty = Quantity::toMilli($qtyStr);
                if ($qty <= 0) throw new SalesException("{$product['code']}: miktar pozitif olmalı");
                $base = Product::converter($product)->convert($qty, $unit, $product['unit']);
                if ($base <= 0) throw new SalesException("{$product['code']}: miktar geçersiz");
                Product::assertWholeQuantity($product, $unit, $qty, $base);
                $priceStr = str_replace(',', '.', trim((string) ($l['unit_price'] ?? '')));
                if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $priceStr)) throw new SalesException("{$product['code']}: birim fiyat geçersiz");
                $price = Money::toKurus($priceStr);
                if ($price <= 0) throw new SalesException("{$product['code']}: birim fiyat sıfır olamaz");
                $bp = InvoiceCalculator::pctToBasisPoints($l['discount_pct'] ?? 0);
                if ($bp < 0 || $bp >= 10000) throw new SalesException("{$product['code']}: iskonto %0 ile %99,99 arasında olmalı");
                $rows[] = ['product' => $product, 'unit' => $unit, 'qty' => $qty, 'base' => $base, 'unit_price' => $price, 'discount_bp' => $bp,
                    'vat_rate' => (int) $product['vat_rate']];
            }
            if ($generalDiscount !== null) {
                $gv = (float) str_replace(',', '.', (string) $generalDiscount['value']);
                if ($gv < 0 || ($generalDiscount['type'] === 'pct' && $gv >= 100)) throw new SalesException('Genel iskonto %0 ile %99,99 arasında olmalı');
                if ($gv == 0) $generalDiscount = null;
            }
            try {
                $totals = $this->calc->calculate(array_map(fn ($r) => ['qty' => Quantity::fromMilli($r['qty']), 'unit_price' => Money::toTl($r['unit_price']),
                    'discount_pct' => $r['discount_bp'] / 100, 'vat_rate' => $r['vat_rate']], $rows), $generalDiscount);
            } catch (\InvalidArgumentException $e) {
                throw new SalesException('Genel iskonto satır toplamından büyük olamaz');
            }
            if ($totals->taxBase() <= 0) throw new SalesException('Fatura tutarı sıfır olamaz');

            $due = date('Y-m-d', strtotime("$date +" . (int) $supplier['payment_term_days'] . ' days'));
            $number = DocumentNumber::formatted('purchase', 'ALS', (int) substr($date, 0, 4));
            $id = Db::insert('invoices', [
                'number' => $number, 'uuid' => uuid4(), 'direction' => 'purchase', 'account_id' => (int) $supplier['id'],
                'issue_date' => $date, 'due_date' => $due, 'currency' => 'TRY',
                'gross_total' => $totals->gross(), 'line_discount_total' => $totals->lineDiscounts(), 'general_discount_total' => $totals->generalDiscount,
                'tax_base_total' => $totals->taxBase(), 'vat_total' => $totals->vat(), 'grand_total' => $totals->grandTotal(),
                'vat_breakdown' => json_encode($totals->byVatRate), 'supplier_document_no' => $documentNo, 'user_id' => (int) $by['id'],
            ]);
            foreach (array_values($totals->lines) as $i => $t) {
                $r = $rows[$i];
                Db::insert('invoice_lines', [
                    'invoice_id' => $id, 'product_id' => (int) $r['product']['id'], 'unit' => $r['unit'], 'qty' => $r['qty'],
                    'unit_price' => $r['unit_price'], 'discount_bp' => $r['discount_bp'], 'vat_rate' => $r['vat_rate'],
                    'gross' => $t->gross, 'line_discount' => $t->lineDiscount, 'general_discount_share' => $t->generalDiscountShare,
                    'tax_base' => $t->taxBase, 'vat' => $t->vat, 'unit_cost' => null,
                ]);
                if ($warehouseId !== null) {
                    Db::insert('stock_movements', [
                        'product_id' => (int) $r['product']['id'], 'warehouse_id' => $warehouseId, 'qty' => $r['base'], 'type' => 'purchase',
                        'moved_at' => Db::now(), 'document_type' => 'purchase', 'document_id' => $id,
                        'note' => "Alış faturası $documentNo ({$supplier['name']})", 'user_id' => (int) $by['id'],
                    ]);
                }
                // Son alış maliyeti: iskontolar düşülmüş KDV hariç tutar / temel birim miktarı
                Db::update('products', (int) $r['product']['id'], ['cost_price' => Money::divRound($t->taxBase * Quantity::SCALE, $r['base'])]);
            }
            Db::insert('account_transactions', [
                'account_id' => (int) $supplier['id'], 'date' => $date, 'due_date' => $due, 'type' => 'purchase_invoice',
                'document_type' => 'invoice', 'document_id' => $id,
                'description' => "Alış faturası $documentNo ($number)", 'debit' => 0, 'credit' => $totals->grandTotal(), 'user_id' => (int) $by['id'],
            ]);
            return Db::find('invoices', $id);
        });
    }

    /** @param array{due_date?:string, bank?:string, number?:string} $cheque kendi çekimizle ödemede zorunlu */
    public function pay(array $supplier, string $amount, string $date, string $method, array $by, ?string $description = null, array $cheque = []): array
    {
        $this->assertTlSupplier($supplier);
        if (!isset(self::PAYMENT_METHODS[$method])) throw new SalesException('Geçersiz ödeme şekli');
        $amountStr = str_replace(',', '.', trim($amount));
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amountStr)) throw new SalesException('Tutar geçersiz (en fazla 2 ondalık)');
        $kurus = Money::toKurus($amountStr);
        if ($kurus <= 0) throw new SalesException('Tutar pozitif olmalı');
        if ($kurus > Product::MAX_PRICE_KURUS) throw new SalesException('Tutar çok büyük, lütfen kontrol edin');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > Db::today()) throw new SalesException('Ödeme tarihi bugünden sonra olamaz');
        $isCheque = $method === 'cheque';
        if ($isCheque) {
            $due = trim((string) ($cheque['due_date'] ?? ''));
            $no = trim((string) ($cheque['number'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < $date) throw new SalesException('Çek vadesi ödeme tarihinden önce olamaz');
            if ($due > date('Y-m-d', strtotime("$date +2 years"))) throw new SalesException('Çek vadesi 2 yıldan uzun olamaz');
            if ($no === '' || mb_strlen($no) > 50) throw new SalesException('Çek no zorunlu');
            if (Db::value("SELECT id FROM payments WHERE direction = 'out' AND method = 'cheque' AND cheque_number = ?", [$no])) {
                throw new SalesException("$no numaralı kendi çekimiz zaten kayıtlı");
            }
        }

        return Db::transaction(function () use ($supplier, $kurus, $date, $method, $by, $description, $isCheque, $cheque) {
            $number = DocumentNumber::formatted('payment_out', 'ODM', (int) substr($date, 0, 4));
            $id = Db::insert('payments', [
                'number' => $number, 'account_id' => (int) $supplier['id'], 'direction' => 'out', 'method' => $method, 'date' => $date,
                'amount' => $kurus, 'currency' => 'TRY', 'description' => $description ? mb_substr(trim($description), 0, 255) : 'Tedarikçi ödemesi',
                'cheque_due_date' => $isCheque ? $cheque['due_date'] : null, 'cheque_bank' => $isCheque ? (trim((string) ($cheque['bank'] ?? '')) ?: null) : null,
                'cheque_number' => $isCheque ? trim((string) $cheque['number']) : null, 'cheque_status' => $isCheque ? 'given' : null,
                'user_id' => (int) $by['id'],
            ]);
            Db::insert('account_transactions', [
                'account_id' => (int) $supplier['id'], 'date' => $date, 'due_date' => $date, 'type' => 'payment_out',
                'document_type' => 'payment', 'document_id' => $id,
                'description' => self::PAYMENT_METHODS[$method] . " ödeme $number" . ($isCheque ? " (çek {$cheque['number']}, vade {$cheque['due_date']})" : ''),
                'debit' => $kurus, 'credit' => 0, 'user_id' => (int) $by['id'],
            ]);
            return Db::find('payments', $id);
        });
    }

    /** Kendi çekimiz vadesinde bankadan ödendi / karşılıksız çıktı (karşılıksız: tedarikçiye borç geri yazılır). */
    public function settleGivenCheque(array $payment, bool $paid, array $by): array
    {
        return Db::transaction(function () use ($payment, $paid, $by) {
            $payment = Db::find('payments', (int) $payment['id'], true);
            if ($payment['direction'] !== 'out' || $payment['method'] !== 'cheque' || $payment['cheque_status'] !== 'given') throw new SalesException('Bekleyen verilmiş çek değil');
            $payment = Db::update('payments', (int) $payment['id'], ['cheque_status' => $paid ? 'paid' : 'bounced']);
            if (!$paid) {
                Db::insert('account_transactions', [
                    'account_id' => (int) $payment['account_id'], 'date' => Db::today(), 'due_date' => Db::today(), 'type' => 'cheque_bounced',
                    'document_type' => 'payment', 'document_id' => (int) $payment['id'],
                    'description' => "Karşılıksız kalan kendi çekimiz {$payment['cheque_number']} ({$payment['number']})",
                    'debit' => 0, 'credit' => (int) $payment['amount'], 'user_id' => (int) $by['id'],
                ]);
            }
            return $payment;
        });
    }

    /**
     * Tedarikçiye mal iadesi. Bizim düzenlediğimiz İADE faturasıdır (GİB fatura numarası serimizden), UBL-TR "IADE" tipi,
     * tedarikçinin faturasına atıfla. Miktar faturadaki kalanı ve depodaki stoğu aşamaz; tutar orijinal satırdan oransal
     * (tam iade alış faturasını kuruşu kuruşuna sıfırlar); stok çıkar; tedarikçi carisi BORÇLANIR (borcumuz azalır).
     * @param array<int, string|int|float> $quantities alış faturası satır id => iade miktarı (satırdaki birimde)
     */
    public function returnToSupplier(array $purchase, array $quantities, int $warehouseId, array $by, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) throw new SalesException('İade gerekçesi yazın');
        if (($purchase['direction'] ?? '') !== 'purchase') throw new SalesException('Yalnızca alış faturası tedarikçiye iade edilebilir');
        if (!Db::one('SELECT id FROM warehouses WHERE id = ?', [$warehouseId])) throw new SalesException('Depo bulunamadı');

        return Db::transaction(function () use ($purchase, $quantities, $warehouseId, $by, $reason) {
            Db::find('invoices', (int) $purchase['id'], true);
            $supplier = Db::find('accounts', (int) $purchase['account_id']);
            $date = Db::today();
            $rows = [];
            foreach ($quantities as $lineId => $qty) {
                $qty = trim(str_replace(',', '.', (string) $qty));
                if ($qty === '' || (float) $qty <= 0) continue;
                if (!preg_match('/^\d{1,7}(\.\d{1,3})?$/', $qty)) throw new SalesException('İade miktarı geçersiz');
                $line = Db::one('SELECT * FROM invoice_lines WHERE id = ? AND invoice_id = ?', [(int) $lineId, (int) $purchase['id']])
                    ?? throw new SalesException('Fatura satırı bulunamadı');
                $product = Db::find('products', (int) $line['product_id'], true);
                $prev = Db::one('SELECT COALESCE(SUM(qty), 0) AS qty, COALESCE(SUM(tax_base), 0) AS base, COALESCE(SUM(vat), 0) AS vat,
                    COALESCE(SUM(gross), 0) AS gross, COALESCE(SUM(line_discount), 0) AS ld, COALESCE(SUM(general_discount_share), 0) AS gd
                    FROM invoice_lines WHERE return_of_line_id = ?', [(int) $line['id']]);
                $left = (int) $line['qty'] - (int) $prev['qty'];
                $rq = Quantity::toMilli($qty);
                if ($rq > $left) throw new SalesException("{$product['code']}: iade miktarı faturadaki kalanı (" . Quantity::fromMilli($left) . " {$line['unit']}) aşıyor");
                $base = Product::converter($product)->convert($rq, $line['unit'], $product['unit']);
                if ($base <= 0) throw new SalesException("{$product['code']}: iade miktarı geçersiz");
                if ($rq !== $left) Product::assertWholeQuantity($product, $line['unit'], $rq, $base);
                $stock = Product::stock((int) $product['id'], $warehouseId);
                if ($base > $stock) throw new SalesException("{$product['code']}: depoda yeterli stok yok (mevcut " . Quantity::fromMilli($stock) . " {$product['unit']})");
                $full = $rq === $left;
                $part = fn (string $col, string $prevCol) => $full ? (int) $line[$col] - (int) $prev[$prevCol] : Money::divRound((int) $line[$col] * $rq, (int) $line['qty']);
                $rows[] = ['line' => $line, 'product' => $product, 'qty' => $rq, 'base' => $base, 'gross' => $part('gross', 'gross'),
                    'line_discount' => $part('line_discount', 'ld'), 'general_discount_share' => $part('general_discount_share', 'gd'),
                    'tax_base' => $part('tax_base', 'base'), 'vat' => $part('vat', 'vat')];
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
            $number = DocumentNumber::invoice((int) substr($date, 0, 4));     // bizim e-Fatura serimiz (İADE tipi)
            $id = Db::insert('invoices', [
                'number' => $number, 'uuid' => uuid4(), 'direction' => 'p_return', 'account_id' => (int) $purchase['account_id'],
                'issue_date' => $date, 'due_date' => $date, 'currency' => 'TRY',
                'gross_total' => $sum('gross'), 'line_discount_total' => $sum('line_discount'), 'general_discount_total' => $sum('general_discount_share'),
                'tax_base_total' => $sum('tax_base'), 'vat_total' => $sum('vat'), 'grand_total' => $grand, 'vat_breakdown' => json_encode($byRate),
                'return_of_id' => (int) $purchase['id'], 'return_reason' => mb_substr($reason, 0, 255),
                'return_document_type' => 'invoice', 'return_document_no' => $number, 'user_id' => (int) $by['id'],
            ]);
            foreach ($rows as $r) {
                $l = $r['line'];
                Db::insert('invoice_lines', [
                    'invoice_id' => $id, 'product_id' => (int) $l['product_id'], 'unit' => $l['unit'], 'qty' => $r['qty'],
                    'unit_price' => (int) $l['unit_price'], 'discount_bp' => (int) $l['discount_bp'], 'vat_rate' => (int) $l['vat_rate'],
                    'gross' => $r['gross'], 'line_discount' => $r['line_discount'], 'general_discount_share' => $r['general_discount_share'],
                    'tax_base' => $r['tax_base'], 'vat' => $r['vat'], 'unit_cost' => null, 'return_of_line_id' => (int) $l['id'],
                ]);
                Db::insert('stock_movements', [
                    'product_id' => (int) $l['product_id'], 'warehouse_id' => $warehouseId, 'qty' => -$r['base'], 'type' => 'purchase_return',
                    'moved_at' => Db::now(), 'document_type' => 'p_return', 'document_id' => $id,
                    'note' => "Tedarikçiye iade $number ({$supplier['name']})", 'user_id' => (int) $by['id'],
                ]);
            }
            Db::insert('account_transactions', [
                'account_id' => (int) $purchase['account_id'], 'date' => $date, 'due_date' => $date, 'type' => 'purchase_return',
                'document_type' => 'invoice', 'document_id' => $id,
                'description' => "İade faturası $number (alış {$purchase['supplier_document_no']}): " . mb_substr($reason, 0, 100),
                'debit' => $grand, 'credit' => 0, 'user_id' => (int) $by['id'],
            ]);
            return Db::find('invoices', $id);
        });
    }

    private function assertTlSupplier(array $a): void
    {
        if ($a['type'] !== 'supplier') throw new SalesException('Bu işlem yalnızca tedarikçi carileri içindir');
        if ($a['currency'] !== 'TRY') throw new SalesException('Dövizli tedarikçinin faturası ve ödemesi döviz ekranından girilir');
        if ($a['deleted_at'] !== null) throw new SalesException('Cari bulunamadı');
    }
}
