<?php

namespace Tests\Feature;

use App\Services\LegacyImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LegacyImportTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = base_path('storage/import/demirtas_eski_kayitlar.xlsx');
        if (!is_file($this->file)) $this->markTestSkipped('Kaynak Excel yok');
        $this->seed();
    }

    private function snapshot(): array
    {
        return [
            'accounts' => DB::table('accounts')->count(),
            'transactions' => DB::table('account_transactions')->count(),
            'balance' => (int) DB::table('account_transactions')->sum(DB::raw('debit - credit')),
            'products' => DB::table('products')->count(),
            'units' => DB::table('product_units')->count(),
            'movements' => DB::table('stock_movements')->count(),
            'stock' => (int) DB::table('stock_movements')->sum('qty'),
        ];
    }

    public function test_aktarim_ikinci_calistirmada_kayit_cogaltmaz(): void
    {
        $svc = app(LegacyImportService::class);
        $svc->run($this->file, '1.000000');
        $first = $this->snapshot();
        $svc->run($this->file, '1.000000');
        $this->assertSame($first, $this->snapshot());
    }

    public function test_aktarim_sonuclari(): void
    {
        $r = app(LegacyImportService::class)->run($this->file, '1.000000');
        $this->assertSame(312, $r['summary']['Cariler']['toplam']);
        $this->assertSame(498, $r['summary']['Ürünler']['toplam']);
        $this->assertSame(295, DB::table('accounts')->count());           // 17 mükerrer birleşti
        $this->assertSame(498, DB::table('products')->count());
        $this->assertSame(0, DB::table('products')->select('code')->groupBy('code')->havingRaw('count(*) > 1')->count());
        $this->assertSame(0, (int) DB::table('stock_movements')->where('qty', '<', 0)->count());

        // Konkordato notlu cari satışa kapalı
        $this->assertTrue((bool) DB::table('accounts')->where('code', '120.01.274')->value('sales_blocked'));
        // Excel'in sildiği sıfır geri geldi
        $this->assertSame('0371606023', DB::table('accounts')->where('code', '120.01.137')->value('tax_id'));
        // KDV dahil fiyat KDV hariçe çevrildi: 33,44 / 1,20 = 27,87
        $this->assertSame(2787, (int) DB::table('products')->where('code', 'DMR-0004')->value('sale_price'));
        // Demir: temel birim KG, 1 TON = 1000 KG
        $pid = DB::table('products')->where('code', 'DMR-0001')->value('id');
        $this->assertSame([1000, 1], array_values((array) DB::table('product_units')->where(['product_id' => $pid, 'unit' => 'TON'])->first(['factor_num', 'factor_den'])));
    }
}
