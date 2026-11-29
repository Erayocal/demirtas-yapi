<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LandingTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $o = []): array
    {
        return array_merge(['name' => 'Ayşe Yılmaz', 'company' => 'Yılmaz Hırdavat', 'phone' => '0532 111 22 33', 'city' => 'Tokat',
            'field_sales' => '3-5', 'kvkk' => '1', 'utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'arama_hirdavat_programi', 'gclid' => 'abc123'], $o);
    }

    public function test_ana_sayfa_seo_etiketleri_ve_yapilandirilmis_veri(): void
    {
        $r = $this->get('/')->assertOk();
        $r->assertSee('<title>Kalfa | Yapı Market ve Hırdavat Toptancı Programı</title>', false);
        $r->assertSee('name="description"', false)->assertSee('application/ld+json', false)->assertSee('"@type":"FAQPage"', false);
        $r->assertSee('"@type":"SoftwareApplication"', false)->assertSee('rel="canonical"', false);
        $this->assertLessThanOrEqual(60, mb_strlen('Kalfa | Yapı Market ve Hırdavat Toptancı Programı'));
        $this->get('/robots.txt')->assertOk()->assertSee('Sitemap:');
        $this->get('/sitemap.xml')->assertOk()->assertSee('<urlset', false);
    }

    public function test_demo_talebi_kaynak_bilgisiyle_kaydedilir_ve_donusum_isaretlenir(): void
    {
        $this->post('/demo-talep', $this->form())->assertRedirect('/demo-tesekkurler');
        $row = DB::table('demo_requests')->first();
        $this->assertSame('Yılmaz Hırdavat', $row->company);
        $this->assertSame(['google', 'cpc', 'arama_hirdavat_programi', 'abc123'], [$row->utm_source, $row->utm_medium, $row->utm_campaign, $row->gclid]);
        $this->assertTrue((bool) $row->kvkk_consent);
        // Dönüşüm etiketi yalnızca gerçek gönderimden hemen sonra; sayfa yenilenince tekrar sayılmaz
        $this->get('/demo-tesekkurler')->assertSee('name="kalfa-lead" content="1"', false);
        $this->get('/demo-tesekkurler')->assertSee('name="kalfa-lead" content="0"', false);
    }

    public function test_kvkk_onayi_zorunlu_ve_bot_tuzagi(): void
    {
        $this->post('/demo-talep', $this->form(['kvkk' => null]))->assertSessionHasErrors('kvkk');
        $this->post('/demo-talep', $this->form(['website' => 'http://spam']))->assertRedirect('/demo-tesekkurler');
        $this->assertSame(0, DB::table('demo_requests')->count());
    }

    public function test_giris_yapmis_kullanici_uygulamaya_yonlenir_ve_patron_talepleri_gorur(): void
    {
        $this->seed();
        $this->post('/demo-talep', $this->form());
        $patron = User::where('role', 'patron')->first();
        $this->actingAs($patron)->get('/')->assertRedirect(route('home'));
        $this->get('/demo-talepleri')->assertOk()->assertSee('Yılmaz Hırdavat')->assertSee('arama_hirdavat_programi');
        $this->actingAs(User::where('role', 'muhasebe')->first())->get('/demo-talepleri')->assertForbidden();
    }
}
