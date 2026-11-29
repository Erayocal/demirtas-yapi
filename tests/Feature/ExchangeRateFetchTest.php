<?php

namespace Tests\Feature;

use App\Services\ExchangeRateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExchangeRateFetchTest extends TestCase
{
    use RefreshDatabase;

    private const XML = '<Tarih_Date><Currency CurrencyCode="EUR"><Unit>1</Unit><ForexBuying>50.1000</ForexBuying><ForexSelling>50.2000</ForexSelling></Currency></Tarih_Date>';

    public function test_hafta_sonu_cuma_kuruna_duser_ve_saklanir(): void
    {
        Http::fake([
            'www.tcmb.gov.tr/kurlar/202611/27112026.xml' => Http::response(self::XML),   // Cuma
            '*' => Http::response('Not Found', 404),                                      // Cmt, Pazar
        ]);
        $svc = app(ExchangeRateService::class);
        $this->assertSame('50.200000', $svc->rateOn('EUR', '2026-11-29'));                  // Pazar
        $this->assertSame('50.100000', $svc->rateOn('EUR', '2026-11-29', 'buying'));
        $this->assertDatabaseHas('exchange_rates', ['date' => '2026-11-27', 'currency' => 'EUR']);
        // 1. çağrı: 29, 28 (404) + 27 (kur) = 3 istek; 2. çağrı: 29, 28 tekrar sorulur, 27 önbellekten = 2 istek
        Http::assertSentCount(5);
    }

    public function test_baglanti_hatasinda_hemen_vazgecer(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $this->assertNull(app(ExchangeRateService::class)->rateOn('EUR', '2026-11-29'));
        Http::assertSentCount(0);
    }
}
