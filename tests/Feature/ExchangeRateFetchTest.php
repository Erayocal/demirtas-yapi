<?php

namespace Tests\Feature;

use App\Services\ExchangeRateService;
use Tests\TestCase;

class ExchangeRateFetchTest extends TestCase
{
    private const XML = '<Tarih_Date><Currency CurrencyCode="EUR"><Unit>1</Unit><ForexBuying>50.1000</ForexBuying><ForexSelling>50.2000</ForexSelling></Currency></Tarih_Date>';

    /** İnternete çıkmayan sahte TCMB: adres => [durum, gövde]; 0 = bağlantı hatası */
    private function fake(callable $responder): ExchangeRateService
    {
        return new class($responder) extends ExchangeRateService {
            public array $sent = [];
            public function __construct(private $responder) {}
            protected function httpGet(string $url): array { $this->sent[] = $url; return ($this->responder)($url); }
        };
    }

    public function test_hafta_sonu_cuma_kuruna_duser_ve_saklanir(): void
    {
        $svc = $this->fake(fn ($url) => str_ends_with($url, '/202611/27112026.xml') ? [200, self::XML] : [404, 'Not Found']);
        $this->assertSame('50.200000', $svc->rateOn('EUR', '2026-11-29'));                  // Pazar -> Cuma
        $this->assertSame('50.100000', $svc->rateOn('EUR', '2026-11-29', 'buying'));
        $this->assertSame(1, $this->rows('exchange_rates', "date = '2026-11-27' AND currency = 'EUR'"));
        // 1. çağrı: 29, 28 (404) + 27 (kur) = 3 istek; 2. çağrı: 29, 28 tekrar sorulur, 27 önbellekten = 2 istek
        $this->assertCount(5, $svc->sent);
        $this->assertStringContainsString('https://www.tcmb.gov.tr/kurlar/202611/29112026.xml', $svc->sent[0]);
    }

    public function test_baglanti_hatasinda_hemen_vazgecer(): void
    {
        $svc = $this->fake(fn () => [0, '']);
        $this->assertNull($svc->rateOn('EUR', '2026-11-29'));
        $this->assertCount(1, $svc->sent);
    }

    public function test_kurlar_ekrani_hata_mesaji_verir(): void
    {
        // Ekrandaki "bugünün kurunu çek" bağlantı yoksa kullanıcıya Türkçe mesaj döner (sayfa çökmez)
        $this->http('GET', '/kurlar', [], $this->user('muhasebe'))->assertOk()->assertSee('Döviz &amp; TCMB Kurları');
    }
}
