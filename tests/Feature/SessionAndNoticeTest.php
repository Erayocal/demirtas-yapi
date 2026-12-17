<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Core\Session;
use Tests\TestCase;

/** Boşta kalan oturumun kapanması ve kullanıcıya verilen uyarılar (stok yetersiz, avans tahsilat). */
class SessionAndNoticeTest extends TestCase
{
    public function test_iki_saat_bosta_kalan_oturum_kapanir(): void
    {
        $patron = $this->user('patron');
        $this->http('GET', '/cariler', [], $patron)->assertOk();
        Session::put('last_seen', time() - 3 * 3600);
        Session::put('user_id', (int) $patron['id']);
        $res = $this->http('GET', '/cariler');
        $res->assertRedirect('/login');
        $this->assertNull(Session::get('user_id'));
        // Aktif kullanımda kapanmaz
        $this->http('GET', '/cariler', [], $patron)->assertOk();
        Session::put('last_seen', time() - 30 * 60);
        $this->http('GET', '/cariler')->assertOk();
    }

    public function test_stok_yetersizse_siparis_alinir_ama_uyarilir(): void
    {
        $c = $this->customer(['code' => '120.01.990', 'risk_limit' => 1_000_000_00]);
        $p = $this->product(['code' => 'AZ-1', 'name' => 'Az stoklu', 'unit' => 'ADET', 'sale_price' => 10_00], [], ['MERKEZ' => 2_000]);
        $this->http('POST', '/siparisler', ['account_id' => $c['id'], 'warehouse_id' => $this->warehouses['MERKEZ'],
            'lines' => [['product_id' => $p['id'], 'unit' => 'ADET', 'qty' => '5']]], $this->user('patron'))->assertRedirect();
        $this->assertSame(1, $this->rows('orders'));
        $this->assertStringContainsString('stok yetersiz: AZ-1 (depoda 2 ADET)', Session::flashed('error'));
    }

    public function test_bakiyeden_fazla_tahsilat_avans_olarak_bildirilir(): void
    {
        $c = $this->customer(['code' => '120.01.991']);
        $this->http('POST', '/tahsilat', ['account_id' => $c['id'], 'method' => 'cash', 'amount' => '150', 'date' => Db::today()], $this->user('muhasebe'))->assertRedirect();
        $this->assertStringContainsString('150,00 TL avans', Session::flashed('ok'));
    }

    public function test_referer_gelmezse_hata_mesaji_ara_yonlendirmede_kaybolmaz(): void
    {
        $c = $this->customer(['code' => '120.01.992', 'risk_limit' => 1_000_000_00, 'salesperson_id' => (int) $this->user('emre@demirtas.test')['id']]);
        $p = $this->product(['code' => 'RF-1', 'name' => 'Ürün', 'unit' => 'ADET', 'sale_price' => 10_00], [], ['MERKEZ' => 10_000]);
        // Referer yok: geri yönlendirme /baslangic'e düşer, o da rol sayfasına yönlendirir
        $this->http('POST', '/siparisler', ['account_id' => $c['id'], 'warehouse_id' => $this->warehouses['MERKEZ'],
            'lines' => [['product_id' => $p['id'], 'unit' => 'ADET', 'qty' => '1', 'discount_pct' => '100']]], $this->user('emre@demirtas.test'), ['Referer' => ''])->assertRedirect('/baslangic');
        $this->http('GET', '/baslangic', [], $this->user('emre@demirtas.test'))->assertRedirect('/siparisler');
        $this->http('GET', '/siparisler', [], $this->user('emre@demirtas.test'))->assertOk()->assertSee('%99,99');
    }
}
