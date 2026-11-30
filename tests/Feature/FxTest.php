<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Account;
use App\Services\ExchangeRateService;
use App\Services\FxService;
use App\Services\SalesException;
use Tests\TestCase;

class FxTest extends TestCase
{
    private array $sup;
    private array $u;
    private FxService $fx;

    protected function setUp(): void
    {
        parent::setUp();
        // TCMB yerine sabit kurlar (testler internete çıkmaz)
        $this->fx = new FxService(new class extends ExchangeRateService {
            public array $map = ['2026-01-10' => '30.000000', '2026-02-10' => '32.000000', '2026-03-10' => '29.500000', '2026-11-29' => '36.000000'];
            public function rateOn(string $currency, string $date, ?string $type = null): ?string { return $this->map[$date] ?? null; }
        });
        $this->u = $this->user('muhasebe');
        $this->sup = $this->customer(['code' => '320.01.900', 'type' => 'supplier', 'name' => 'EUR Tedarikçi', 'currency' => 'EUR', 'payment_term_days' => 0, 'risk_limit' => null]);
    }

    private function fxBal(): int { return Account::fxBalance($this->sup); }
    private function bal(): int { return Account::balance((int) $this->sup['id']); }

    public function test_fatura_kuru_tcmbden_otomatik_alinir(): void
    {
        $t = $this->fx->purchaseInvoice($this->sup, '1000', '2026-01-10', 'A-1', $this->u);
        $this->assertSame('30.000000', (string) $t['fx_rate']);
        $this->assertSame(30_000_00, (int) $t['credit']);
        $this->assertSame(-1000_00, $this->fxBal());
        $this->assertSame(-30_000_00, $this->bal());
    }

    public function test_kur_artinca_odemede_kur_farki_gideri(): void
    {
        $this->fx->purchaseInvoice($this->sup, '1000', '2026-01-10', 'A-1', $this->u);     // 30.000 TL
        $r = $this->fx->payment($this->sup, '1000', '2026-02-10', 'transfer', $this->u);   // 32.000 TL ödendi
        $this->assertSame(2_000_00, $r['fx_difference']);
        $this->assertSame(0, $this->fxBal());
        $this->assertSame(0, $this->bal());               // EUR sıfırsa TL de sıfır
        $this->assertSame(1, $this->rows('account_transactions', "type = 'fx_difference' AND credit = ?", [2_000_00]));
    }

    public function test_kur_dusunce_kur_farki_geliri_ve_fifo(): void
    {
        $this->fx->purchaseInvoice($this->sup, '1000', '2026-01-10', 'A-1', $this->u);     // 1000 @30
        $this->fx->purchaseInvoice($this->sup, '500', '2026-02-10', 'A-2', $this->u);      // 500 @32
        // 1200 EUR @29,5: önce 1000@30 (30.000), sonra 200@32 (6.400) -> defter 36.400, ödenen 35.400
        $r = $this->fx->payment($this->sup, '1200', '2026-03-10', 'transfer', $this->u);
        $this->assertSame(-1_000_00, $r['fx_difference']);
        $this->assertSame([1000_00, 200_00], array_column($r['matched'], 'fx'));
        $this->assertSame(-300_00, $this->fxBal());
        $this->assertSame(-9_600_00, $this->bal());
        $this->fx->payment($this->sup, '300', '2026-11-29', 'transfer', $this->u);
        $this->assertSame(0, $this->fxBal());
        $this->assertSame(0, $this->bal());
    }

    public function test_parca_parca_odemede_kurus_kaybolmaz(): void
    {
        $this->fx->purchaseInvoice($this->sup, '100', '2026-01-10', 'A-1', $this->u, '30.333333');   // 3.033,33
        foreach (['33.33', '33.33', '33.34'] as $p) $this->fx->payment($this->sup, $p, '2026-02-10', 'cash', $this->u);
        $this->assertSame(0, $this->fxBal());
        $this->assertSame(0, $this->bal());
    }

    public function test_acik_borctan_fazla_odenemez(): void
    {
        $this->fx->purchaseInvoice($this->sup, '100', '2026-01-10', 'A-1', $this->u);
        $this->expectException(SalesException::class);
        $this->fx->payment($this->sup, '100.01', '2026-02-10', 'cash', $this->u);
    }

    public function test_tl_cariye_doviz_islemi_yapilamaz(): void
    {
        $tl = $this->customer(['code' => '320.01.901', 'type' => 'supplier']);
        $this->expectException(SalesException::class);
        $this->fx->purchaseInvoice($tl, '100', '2026-01-10', 'A-1', $this->u);
    }

    public function test_kur_yoksa_islem_yapilmaz(): void
    {
        $this->expectException(SalesException::class);
        $this->fx->purchaseInvoice($this->sup, '100', '2026-04-01', 'A-1', $this->u);
    }

    public function test_degerleme(): void
    {
        $this->fx->purchaseInvoice($this->sup, '1000', '2026-01-10', 'A-1', $this->u);
        $v = $this->fx->valuation($this->sup, '2026-11-29');
        $this->assertSame(-36_000_00, $v['current']);
        $this->assertSame(-6_000_00, $v['difference']);   // bugün kapatılsa 6.000 TL kur farkı gideri
    }

    public function test_tcmbye_ulasilamazsa_kur_elle_girilir_ve_kaydedilir(): void
    {
        $this->http('POST', '/kurlar/manuel', ['date' => '2026-11-27', 'buying' => '36,1', 'selling' => '36,25'], $this->u);
        $row = Db::one("SELECT * FROM exchange_rates WHERE date = '2026-11-27' AND currency = 'EUR'");
        $this->assertSame('MANUEL', $row['source']);
        $this->assertEquals(36.25, (float) $row['selling']);
        $this->assertNotEmpty($this->rows('audit_logs', "event = 'fx_rate_manual'"));
        $this->assertSame('36.250000', (new ExchangeRateService())->rateOn('EUR', '2026-11-27', 'selling'));

        $this->http('POST', '/kurlar/manuel', ['date' => '2026-11-26', 'buying' => '37', 'selling' => '36'], $this->u);
        $this->assertNull(Db::one("SELECT id FROM exchange_rates WHERE date = '2026-11-26'"));
        $this->http('POST', '/kurlar/manuel', ['date' => '2026-11-26', 'buying' => '36', 'selling' => '36.5'], $this->user('satisci'))->assertStatus(403);
    }
}
