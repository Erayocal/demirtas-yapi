<?php

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Domain\Import\CariImportPlanner;
use App\Domain\Import\ProductImportPlanner;
use App\Domain\Import\RowResult;
use App\Domain\Import\XlsxReader;
use App\Domain\Support\Money;

/**
 * Eski Excel kayıtlarını sisteme aktarır.
 *
 * TEKRAR ÇALIŞTIRILABİLİRLİK: Her kayıt, Excel satırının içeriğinden türetilen sabit bir
 * legacy_key ile yazılır ve upsert edilir (INSERT ... ON DUPLICATE KEY UPDATE). İkinci çalıştırmada
 * aynı anahtarlar bulunur, kayıtlar GÜNCELLENİR ama ÇOĞALMAZ. Açılış hareketleri ve açılış stokları da
 * kendi anahtarlarıyla yazıldığından bakiye/stok iki kez eklenmez.
 *
 * Tüm aktarım tek bir veritabanı transaction'ı içindedir: yarıda hata olursa hiçbir şey yazılmaz.
 */
final class LegacyImportService
{
    public const OPENING_DATE = '2025-12-31';

    public const ASSUMPTIONS = [
        'Açılış bakiyeleri ve stoklar 31.12.2025 tarihli tek bir açılış hareketi olarak yazıldı; yaşlandırmada bu tarih vade kabul edildi.',
        'Aynı VKN/TCKN = aynı firma. Mükerrer kartlar birleştirildi, bakiyeleri silinmeden ana karta ayrı satır olarak eklendi (muhasebe çift kayıt olup olmadığını teyit etmeli).',
        'VKN\'si olmayan ama ismi benzeyen kartlar otomatik birleştirilmedi, sadece uyarı verildi.',
        'Risk limiti boş olan müşteriye limit 0 verildi (siparişleri patron onayına düşer). "limitsiz" yazanlar limitsiz.',
        'B/A boşsa müşteri borçlu, tedarikçi alacaklı kabul edildi. Negatif tutarlar ters yönde kaydedildi.',
        '"?" ve "yaklaşık 15 bin" gibi kesin olmayan bakiyeler aktarılmadı; kart açıldı, bakiye muhasebe tarafından girilmeli.',
        'KDV %18 -> %20, %8 -> %10 (10.07.2023 oran değişikliği).',
        '"KDV dahil" yazan fiyatlar KDV hariçe çevrildi; diğer fiyatlar KDV hariç kabul edildi (Açıklama sayfası).',
        'Negatif, "sayılacak" veya okunamayan stoklar 0 ile açıldı ve sayım listesine alındı. Stoklar Ekim 2025 sayımından sonra elle güncellendiği için tüm ürünlerde ilk ay sayım önerilir.',
        'Çakışan stok kodlarında kod, kategorisi kod önekiyle uyan üründe kaldı; diğerine yeni kod verildi. Yeni kodlar mevcut en büyük numaradan devam eder (boşluklar doldurulmaz; silinmiş bir kod yeniden kullanılmasın diye).',
        'EUR bakiyeler TCMB 31.12.2025 döviz satış kuruyla TL\'ye çevrildi (ayarla değiştirilebilir); döviz tutarı ayrıca saklanır.',
        'Ayrılan satışçı ("Hakan Bey") cariye atanmadı.',
    ];

    public function __construct(private readonly ExchangeRateService $rates = new ExchangeRateService()) {}

    /** @return array{run_id: int, summary: array, cari: RowResult[], products: RowResult[]} */
    public function run(string $path, ?string $eurRate = null, ?int $userId = null): array
    {
        $sheets = XlsxReader::read($path);
        $cari = (new CariImportPlanner())->plan($sheets['Cariler'] ?? throw new \RuntimeException('"Cariler" sayfası yok'));
        // Ürün tedarikçilerini eşleştirmek için cari isim anahtarları
        $suppliers = $all = [];
        foreach ($cari as $r) {
            $code = $r->mergedInto ?? $r->record['code'];
            $all[$r->record['match_key']] ??= $code;
            if ($r->record['type'] === 'supplier') $suppliers[$r->record['match_key']] ??= $code;
        }
        $products = (new ProductImportPlanner())->plan($sheets['Ürünler'] ?? throw new \RuntimeException('"Ürünler" sayfası yok'), $suppliers, $all);
        $eurRate ??= $this->rates->rateOn('EUR', self::OPENING_DATE);

        return Db::transaction(function () use ($cari, $products, $path, $eurRate, $userId) {
            $now = Db::now();
            $warehouses = $this->ensureWarehouses();
            $salespeople = array_column(Db::all("SELECT id, name FROM users WHERE role = 'satisci'"), 'id', 'name');

            // ---- Cariler
            $accountCols = ['code', 'type', 'name', 'tax_id', 'tax_id_type', 'tax_office', 'phone', 'email', 'city',
                'district', 'currency', 'risk_limit', 'risk_unlimited', 'cash_only', 'sales_blocked', 'is_active',
                'salesperson_id', 'last_activity_date', 'note', 'updated_at'];
            foreach ($cari as $r) {
                if ($r->mergedInto || $r->skipReason) continue;
                $rec = $r->record;
                Db::upsert('accounts', [
                    'code' => $rec['code'], 'type' => $rec['type'], 'name' => $rec['name'],
                    'tax_id' => $rec['tax_id'], 'tax_id_type' => $rec['tax_id_type'], 'tax_office' => $rec['tax_office'],
                    'phone' => $rec['phone'], 'email' => $rec['email'], 'city' => $rec['city'], 'district' => $rec['district'],
                    'currency' => $rec['currency'], 'risk_limit' => $rec['risk_limit'], 'risk_unlimited' => $rec['risk_unlimited'],
                    'cash_only' => $rec['cash_only'], 'sales_blocked' => $rec['sales_blocked'], 'is_active' => $rec['is_active'],
                    'salesperson_id' => $rec['salesperson'] ? ($salespeople[$rec['salesperson']] ?? null) : null,
                    'last_activity_date' => $rec['last_activity_date'], 'note' => $rec['note'],
                    'legacy_key' => $rec['legacy_key'], 'created_at' => $now, 'updated_at' => $now,
                ], $accountCols);
            }
            $accountIds = array_column(Db::all('SELECT id, code FROM accounts WHERE legacy_key IS NOT NULL'), 'id', 'code');

            foreach ($cari as $r) {
                if ($r->mergedInto || $r->skipReason) continue;
                foreach ($r->record['opening_entries'] as $i => $e) {
                    $tl = $e['amount'];
                    $fx = null; $rate = null;
                    if ($e['currency'] === 'EUR') {
                        if ($eurRate === null) {
                            $r->warn('EUR kuru bulunamadı: açılış bakiyesi yazılmadı (--eur-rate ile tekrar çalıştırın)');
                            continue;
                        }
                        $fx = $e['amount'];
                        $rate = $eurRate;
                        $tl = Money::divRound($fx * (int) round((float) $eurRate * 1_000_000), 1_000_000);
                        $r->fix('EUR açılış ' . Money::format(abs($fx)) . " € × $eurRate (TCMB 31.12.2025 kuru) = " . Money::format(abs($tl)) . ' TL');
                    }
                    Db::upsert('account_transactions', [
                        'account_id' => $accountIds[$r->record['code']], 'date' => self::OPENING_DATE, 'due_date' => self::OPENING_DATE,
                        'type' => 'opening', 'description' => $e['label'],
                        'debit' => max($tl, 0), 'credit' => max(-$tl, 0),
                        'currency' => $e['currency'], 'fx_amount' => $fx, 'fx_rate' => $rate,
                        'user_id' => $userId, 'legacy_key' => sha1($r->record['legacy_key'] . "|opening|$i"),
                        'created_at' => $now, 'updated_at' => $now,
                    ], ['account_id', 'description', 'debit', 'credit', 'currency', 'fx_amount', 'fx_rate', 'updated_at']);
                }
            }

            // ---- Ürünler
            foreach ($products as $r) {
                if ($r->skipReason) continue;
                $rec = $r->record;
                Db::upsert('products', [
                    'code' => $rec['code'], 'name' => $rec['name'], 'category' => $rec['category'], 'unit' => $rec['unit'],
                    'vat_rate' => $rec['vat_rate'], 'cost_price' => $rec['cost_price'], 'sale_price' => $rec['sale_price'],
                    'critical_stock' => $rec['critical_stock'] !== null ? $rec['critical_stock'] * 1000 : null,
                    'barcode' => $rec['barcode'],
                    'supplier_account_id' => $rec['supplier_code'] ? ($accountIds[$rec['supplier_code']] ?? null) : null,
                    'legacy_key' => $rec['legacy_key'], 'created_at' => $now, 'updated_at' => $now,
                ], ['code', 'name', 'category', 'unit', 'vat_rate', 'cost_price', 'sale_price',
                    'critical_stock', 'barcode', 'supplier_account_id', 'updated_at']);
            }
            $productIds = array_column(Db::all('SELECT id, legacy_key FROM products WHERE legacy_key IS NOT NULL'), 'id', 'legacy_key');
            foreach ($products as $r) {
                if ($r->skipReason) continue;
                $pid = (int) $productIds[$r->record['legacy_key']];
                Db::run('DELETE FROM product_units WHERE product_id = ?', [$pid]);
                foreach ($r->record['alt_units'] as $unit => [$num, $den]) {
                    Db::insert('product_units', ['product_id' => $pid, 'unit' => $unit, 'factor_num' => $num, 'factor_den' => $den]);
                }
                foreach ($r->record['opening_stock'] as $wh => $qty) {
                    Db::upsert('stock_movements', [
                        'product_id' => $pid, 'warehouse_id' => $warehouses[$wh], 'qty' => $qty, 'type' => 'opening',
                        'moved_at' => self::OPENING_DATE . ' 23:59:59', 'note' => 'Açılış stoğu (Excel aktarımı)',
                        'user_id' => $userId, 'legacy_key' => sha1($r->record['legacy_key'] . "|stock|$wh"),
                        'created_at' => $now, 'updated_at' => $now,
                    ], ['qty', 'updated_at']);
                }
            }

            // ---- Rapor kaydı
            $summary = self::summarize($cari, $products);
            $runId = Db::insert('import_runs', [
                'file_name' => basename($path), 'file_sha1' => sha1_file($path), 'summary' => json_encode($summary, JSON_UNESCAPED_UNICODE),
                'user_id' => $userId,
            ]);
            foreach (array_merge($cari, $products) as $r) {
                Db::insert('import_row_results', [
                    'import_run_id' => $runId, 'sheet' => $r->sheet, 'excel_row' => $r->excelRow,
                    'original_code' => $r->originalCode, 'name' => $r->name, 'status' => $r->status(),
                    'new_code' => $r->mergedInto ?? ($r->record['code'] ?? null),
                    'corrections' => implode("\n", $r->corrections) ?: null, 'warnings' => implode("\n", $r->warnings) ?: null,
                ]);
            }
            Audit::record('import', 'import_runs', $runId, null, $summary);
            return ['run_id' => $runId, 'summary' => $summary, 'cari' => $cari, 'products' => $products];
        });
    }

    /** @return array<string,int> depo kodu => id */
    private function ensureWarehouses(): array
    {
        foreach ([['MERKEZ', 'Merkez Depo'], ['OSB', 'Organize Sanayi Deposu']] as [$code, $name]) {
            Db::upsert('warehouses', ['code' => $code, 'name' => $name, 'created_at' => Db::now(), 'updated_at' => Db::now()], ['name', 'updated_at']);
        }
        $ids = array_column(Db::all('SELECT id, code FROM warehouses'), 'id', 'code');
        return ['merkez' => (int) $ids['MERKEZ'], 'osb' => (int) $ids['OSB']];
    }

    public static function summarize(array $cari, array $products): array
    {
        $s = [];
        foreach (['Cariler' => $cari, 'Ürünler' => $products] as $sheet => $rows) {
            $s[$sheet] = ['toplam' => count($rows)];
            foreach ($rows as $r) $s[$sheet][$r->status()] = ($s[$sheet][$r->status()] ?? 0) + 1;
            $s[$sheet]['uyarılı satır'] = count(array_filter($rows, fn ($r) => $r->warnings));
        }
        return $s;
    }
}
