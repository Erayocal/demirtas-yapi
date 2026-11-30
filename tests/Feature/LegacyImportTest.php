<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Services\LegacyImportService;
use Tests\TestCase;

class LegacyImportTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = dirname(__DIR__, 2) . '/database/data/demirtas_eski_kayitlar.xlsx';
    }

    private function snapshot(): array
    {
        return [
            'accounts' => $this->rows('accounts'),
            'transactions' => $this->rows('account_transactions'),
            'balance' => Db::int('SELECT COALESCE(SUM(debit - credit), 0) FROM account_transactions'),
            'products' => $this->rows('products'),
            'units' => $this->rows('product_units'),
            'movements' => $this->rows('stock_movements'),
            'stock' => Db::int('SELECT COALESCE(SUM(qty), 0) FROM stock_movements'),
        ];
    }

    public function test_aktarim_ikinci_calistirmada_kayit_cogaltmaz(): void
    {
        $svc = new LegacyImportService();
        $svc->run($this->file, '1.000000');
        $first = $this->snapshot();
        $svc->run($this->file, '1.000000');
        $this->assertSame($first, $this->snapshot());
    }

    public function test_aktarim_sonuclari(): void
    {
        $r = (new LegacyImportService())->run($this->file, '1.000000');
        $this->assertSame(312, $r['summary']['Cariler']['toplam']);
        $this->assertSame(498, $r['summary']['Ürünler']['toplam']);
        $this->assertSame(284, $r['summary']['Cariler']['DÜZELTİLEREK AKTARILDI']);
        $this->assertSame(17, $r['summary']['Cariler']['BİRLEŞTİRİLDİ']);
        $this->assertSame(295, $this->rows('accounts'));           // 17 mükerrer birleşti
        $this->assertSame(498, $this->rows('products'));
        $this->assertSame(0, Db::int('SELECT COUNT(*) FROM (SELECT code FROM products GROUP BY code HAVING COUNT(*) > 1) x'));
        $this->assertSame(0, $this->rows('stock_movements', 'qty < 0'));
        // Konkordato notlu cari satışa kapalı
        $this->assertSame(1, (int) Db::value("SELECT sales_blocked FROM accounts WHERE code = '120.01.274'"));
        // Excel'in sildiği sıfır geri geldi
        $this->assertSame('0371606023', Db::value("SELECT tax_id FROM accounts WHERE code = '120.01.137'"));
        // KDV dahil fiyat KDV hariçe çevrildi: 33,44 / 1,20 = 27,87
        $this->assertSame(2787, (int) Db::value("SELECT sale_price FROM products WHERE code = 'DMR-0004'"));
        // Demir: temel birim KG, 1 TON = 1000 KG
        $u = Db::one("SELECT factor_num, factor_den FROM product_units u JOIN products p ON p.id = u.product_id WHERE p.code = 'DMR-0001' AND u.unit = 'TON'");
        $this->assertSame([1000, 1], [(int) $u['factor_num'], (int) $u['factor_den']]);
    }

    public function test_kur_bulunamazsa_eur_acilis_yazilmaz_uyari_verilir(): void
    {
        // TCMB'ye ulaşılamayan ortam: tahmini kurla yanlış tutar yazmak yerine satır uyarıyla atlanır
        $svc = new LegacyImportService(new class extends \App\Services\ExchangeRateService {
            public function rateOn(string $currency, string $date, ?string $type = null): ?string { return null; }
        });
        $r = $svc->run($this->file);
        $this->assertSame(0, $this->rows('account_transactions', "currency = 'EUR'"));
        $this->assertGreaterThan(0, $this->rows('import_row_results', "warnings LIKE '%EUR kuru bulunamadı%'"));
        $this->assertSame(312, $r['summary']['Cariler']['toplam']);
    }
}
