<?php

namespace Tests\Feature;

use App\Core\Db;
use Tests\TestCase;

class LandingTest extends TestCase
{
    private function form(array $o = []): array
    {
        return array_filter(array_merge(['name' => 'Ayşe Yılmaz', 'company' => 'Yılmaz Hırdavat', 'phone' => '0532 111 22 33', 'city' => 'Tokat',
            'field_sales' => '3-5', 'kvkk' => '1', 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'arama_hirdavat_programi', 'gclid' => 'abc123'], $o),
            fn ($v) => $v !== null);
    }

    public function test_ana_sayfa_seo_etiketleri_ve_yapilandirilmis_veri(): void
    {
        $r = $this->http('GET', '/')->assertOk();
        $r->assertSee('<title>Kalfa | Yapı Market ve Hırdavat Toptancı Programı</title>');
        $r->assertSee('name="description"')->assertSee('application/ld+json')->assertSee('"@type":"FAQPage"');
        $r->assertSee('"@type":"SoftwareApplication"')->assertSee('rel="canonical"');
        $this->assertLessThanOrEqual(60, mb_strlen('Kalfa | Yapı Market ve Hırdavat Toptancı Programı'));
        $this->http('GET', '/robots.txt')->assertOk()->assertSee('Sitemap:');
        $this->http('GET', '/sitemap.xml')->assertOk()->assertSee('<urlset');
    }

    public function test_demo_talebi_kaynak_bilgisiyle_kaydedilir_ve_donusum_isaretlenir(): void
    {
        $this->http('POST', '/demo-talep', $this->form())->assertRedirect('/demo-tesekkurler');
        $row = Db::one('SELECT * FROM demo_requests LIMIT 1');
        $this->assertSame('Yılmaz Hırdavat', $row['company']);
        $this->assertSame(['google', 'cpc', 'arama_hirdavat_programi', 'abc123'], [$row['utm_source'], $row['utm_medium'], $row['utm_campaign'], $row['gclid']]);
        $this->assertSame(1, (int) $row['kvkk_consent']);
        // Dönüşüm etiketi yalnızca gerçek gönderimden hemen sonra; sayfa yenilenince tekrar sayılmaz
        $this->http('GET', '/demo-tesekkurler')->assertSee('name="kalfa-lead" content="1"');
        $this->http('GET', '/demo-tesekkurler')->assertSee('name="kalfa-lead" content="0"');
    }

    public function test_kvkk_onayi_zorunlu_ve_bot_tuzagi(): void
    {
        $this->http('POST', '/demo-talep', $this->form(['kvkk' => null]))->assertSessionHasErrors('kvkk');
        $this->http('POST', '/demo-talep', $this->form(['website' => 'http://spam']))->assertRedirect('/demo-tesekkurler');
        $this->assertSame(0, $this->rows('demo_requests'));
    }

    public function test_giris_yapmis_kullanici_uygulamaya_yonlenir_ve_patron_talepleri_gorur(): void
    {
        $this->http('POST', '/demo-talep', $this->form());
        $patron = $this->user('patron');
        $this->http('GET', '/', [], $patron)->assertRedirect('/baslangic');
        $this->http('GET', '/demo-talepleri', [], $patron)->assertOk()->assertSee('Yılmaz Hırdavat')->assertSee('arama_hirdavat_programi');
        $this->http('GET', '/demo-talepleri', [], $this->user('muhasebe'))->assertForbidden();
    }

    public function test_olcum_kimlikleri_ortam_degiskeninden(): void
    {
        \App\Core\Config::set('GA4_MEASUREMENT_ID', 'G-TEST123');
        $this->http('GET', '/')->assertSee('name="kalfa-ga4" content="G-TEST123"')->assertSee('name="kalfa-pixel" content=""');
        \App\Core\Config::set('GA4_MEASUREMENT_ID', '');
    }
}
