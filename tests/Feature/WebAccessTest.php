<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Order;
use App\Models\Product;
use App\Services\LegacyImportService;
use App\Services\SalesService;
use Tests\TestCase;

class WebAccessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new LegacyImportService())->run(dirname(__DIR__, 2) . '/database/data/demirtas_eski_kayitlar.xlsx', '1.000000');
    }

    private function wh(): int { return $this->warehouses['MERKEZ']; }

    private function openCustomer(): array
    {
        return Db::one("SELECT * FROM accounts WHERE type = 'customer' AND risk_unlimited = 1 AND sales_blocked = 0 AND is_active = 1 ORDER BY id LIMIT 1");
    }

    public function test_misafir_girise_yonlendirilir(): void
    {
        $this->http('GET', '/cariler')->assertRedirect('/login');
        $this->http('GET', '/api/mobile/sync', [], null, ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_giris_ve_hatali_parola(): void
    {
        $this->http('POST', '/login', ['email' => 'patron@demirtas.test', 'password' => 'yanlis'])->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertNull(\App\Core\Session::get('user_id'));
        $this->http('POST', '/login', ['email' => 'patron@demirtas.test', 'password' => 'Demirtas!2026'])->assertRedirect('/baslangic');
        $this->assertNotNull(\App\Core\Session::get('user_id'));
        $this->assertSame(1, $this->rows('audit_logs', "event = 'login_failed'"));
        $this->assertSame(1, $this->rows('audit_logs', "event = 'login'"));
    }

    public function test_giris_deneme_sayisi_sinirli(): void
    {
        foreach (range(1, 5) as $_) $this->http('POST', '/login', ['email' => 'patron@demirtas.test', 'password' => 'yanlis'])->assertRedirect();
        $this->http('POST', '/login', ['email' => 'patron@demirtas.test', 'password' => 'Demirtas!2026'])->assertStatus(429);
    }

    public function test_patron_tum_ekranlari_acar(): void
    {
        $patron = $this->user('patron');
        $acc = $this->openCustomer();
        $prod = Db::one('SELECT * FROM products ORDER BY id LIMIT 1');
        foreach (['/panel', '/cariler', "/cariler/{$acc['id']}", '/raporlar/yaslandirma', '/urunler', "/urunler/{$prod['id']}",
                     '/stok/kritik', '/siparisler', '/siparisler/yeni', '/onaylar', '/faturalar', '/tahsilat/yeni', '/cekler', '/kurlar',
                     '/islem-kaydi', '/aktarim-raporu', '/aktarim-raporu?durum=BİRLEŞTİRİLDİ', '/demo-talepleri', '/asistan', '/cariler/yeni',
                     "/cariler/{$acc['id']}/duzenle"] as $url) {
            $this->http('GET', $url, [], $patron)->assertOk();
        }
        $this->http('GET', '/aktarim-raporu.xlsx', [], $patron)->assertOk()->assertHeader('Content-Disposition', 'aktarim_raporu.xlsx');
        $this->http('GET', "/cariler/{$acc['id']}/ekstre.pdf", [], $patron)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_yetkisiz_erisim_sunucuda_403(): void
    {
        $depo = $this->user('depo');
        $this->http('GET', '/cariler', [], $depo)->assertForbidden();
        $this->http('GET', '/panel', [], $depo)->assertForbidden();
        $this->http('GET', '/faturalar', [], $depo)->assertForbidden();
        $this->http('POST', '/tahsilat', [], $depo)->assertForbidden();
        $this->http('GET', '/siparisler', [], $depo)->assertOk();
        $this->http('GET', '/stok/kritik', [], $depo)->assertOk();

        $cmn = (int) Db::value("SELECT id FROM products WHERE code = 'CMN-0001'");
        $order = (new SalesService())->createOrder($this->openCustomer(), [['product_id' => $cmn, 'qty' => 1]], $this->user('patron'), $this->wh());

        $satisci = $this->user('satisci');
        $this->http('GET', '/panel', [], $satisci)->assertForbidden();
        $this->http('GET', '/islem-kaydi', [], $satisci)->assertForbidden();
        $this->http('GET', '/raporlar/yaslandirma', [], $satisci)->assertForbidden();
        $this->http('POST', "/siparisler/{$order['id']}/onay", ['karar' => 'onay'], $satisci)->assertForbidden();
        $this->http('POST', "/siparisler/{$order['id']}/fatura", [], $satisci)->assertForbidden();
        $this->http('POST', "/siparisler/{$order['id']}/sevk", ['warehouse_id' => $this->wh(), 'qty' => []], $satisci)->assertForbidden();

        $muhasebe = $this->user('muhasebe');
        $this->http('GET', '/onaylar', [], $muhasebe)->assertForbidden();
        $this->http('GET', '/raporlar/yaslandirma', [], $muhasebe)->assertOk();
    }

    public function test_satisci_baska_satiscinin_carisini_goremez(): void
    {
        $emre = $this->user('emre@demirtas.test');
        $other = Db::one("SELECT * FROM accounts WHERE type = 'customer' AND salesperson_id <> ? ORDER BY id LIMIT 1", [(int) $emre['id']]);
        $own = Db::one('SELECT * FROM accounts WHERE salesperson_id = ? ORDER BY id LIMIT 1', [(int) $emre['id']]);
        $this->http('GET', "/cariler/{$other['id']}", [], $emre)->assertForbidden();
        $this->http('GET', "/cariler/{$own['id']}", [], $emre)->assertOk();
        // Arama kutusu sorguyu geri yazar; sonuç tablosunda başkasının cari KODU olmamalı
        $this->http('GET', '/cariler?q=' . urlencode($other['name']), [], $emre)->assertOk()->assertDontSee('>' . e($other['code']) . '<');
        $this->http('GET', '/cariler?q=' . urlencode($own['name']), [], $emre)->assertOk()->assertSee('>' . e($own['code']) . '<');
    }

    public function test_csrf_tokensiz_istek_reddedilir(): void
    {
        $acc = $this->openCustomer();
        $this->http('POST', '/tahsilat', ['account_id' => $acc['id'], 'method' => 'cash', 'amount' => '10', 'date' => '2026-11-29'],
            $this->user('patron'), [], false)->assertStatus(419);
        $this->assertSame(0, $this->rows('payments'));
    }

    public function test_xss_kacislanir(): void
    {
        $acc = $this->openCustomer();
        Db::update('accounts', (int) $acc['id'], ['name' => '<script>alert(1)</script> Kötü Firma']);
        $this->http('GET', "/cariler/{$acc['id']}", [], $this->user('patron'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>')->assertSee('&lt;script&gt;');
    }

    public function test_sql_enjeksiyonu_etkisiz(): void
    {
        $before = $this->rows('accounts');
        $this->http('GET', "/cariler?q=" . urlencode("x' OR '1'='1"), [], $this->user('patron'))->assertOk();
        $this->http('GET', "/cariler?q=" . urlencode("'; DROP TABLE accounts; --"), [], $this->user('patron'))->assertOk();
        $this->assertSame($before, $this->rows('accounts'));
    }

    public function test_web_uzerinden_siparis_sevk_fatura(): void
    {
        $patron = $this->user('patron');
        $acc = $this->openCustomer();
        $prod = Db::one("SELECT * FROM products WHERE code = 'CMN-0001'");
        $this->http('POST', '/siparisler', [
            'account_id' => $acc['id'], 'warehouse_id' => $this->wh(), 'client_uuid' => '11111111-2222-4333-8444-555555555555',
            'lines' => [['product_id' => $prod['id'], 'unit' => 'TORBA', 'qty' => '10', 'discount_pct' => '5']],
            'general_discount_type' => 'pct', 'general_discount_value' => '2',
        ], $patron)->assertRedirect('/siparisler/');
        $order = Db::one('SELECT * FROM orders LIMIT 1');
        $this->assertSame('approved', $order['status']);

        $before = Product::stock((int) $prod['id'], $this->wh());
        $line = Order::lines((int) $order['id'])[0];
        $this->http('POST', "/siparisler/{$order['id']}/sevk", ['warehouse_id' => $this->wh(), 'qty' => [$line['id'] => '4']], $patron)->assertSessionHas('ok');
        $this->assertSame($before - 4000, Product::stock((int) $prod['id'], $this->wh()));
        $this->http('POST', "/siparisler/{$order['id']}/fatura", ['tumunu_sevk_et' => 1], $patron)->assertRedirect('/faturalar/');
        $this->assertSame(2, $this->rows('dispatches'));
        $this->assertSame(1, $this->rows('invoices'));
        $this->assertSame($before - 10000, Product::stock((int) $prod['id'], $this->wh()));
        $this->http('GET', '/faturalar/' . Db::value('SELECT id FROM invoices LIMIT 1'), [], $patron)->assertOk()->assertSee('DMR2026');
        $this->http('GET', "/siparisler/{$order['id']}", [], $patron)->assertOk()->assertSee('Sevk edildi');
    }

    public function test_is_kurali_hatasi_kullaniciya_mesaj_olarak_doner(): void
    {
        $blocked = Db::one('SELECT * FROM accounts WHERE sales_blocked = 1 LIMIT 1');
        $prod = (int) Db::value("SELECT id FROM products WHERE code = 'CMN-0001'");
        $this->http('POST', '/siparisler', ['account_id' => $blocked['id'], 'warehouse_id' => $this->wh(),
            'lines' => [['product_id' => $prod, 'unit' => 'TORBA', 'qty' => '1']]], $this->user('patron'))
            ->assertRedirect('/onceki-sayfa')->assertSessionHas('error');
    }

    public function test_dogrulama_hatasi_alan_mesaji_doner(): void
    {
        $this->http('POST', '/tahsilat', ['account_id' => '', 'method' => 'cash', 'amount' => 'abc', 'date' => '2026-11-29'], $this->user('patron'))
            ->assertRedirect()->assertSessionHasErrors('account_id');
    }

    public function test_cari_ekleme_ve_vkn_kontrolu(): void
    {
        $patron = $this->user('patron');
        $base = ['code' => '120.99.001', 'type' => 'customer', 'name' => 'Yeni Firma', 'currency' => 'TRY', 'payment_term_days' => '30'];
        $this->http('POST', '/cariler', $base + ['tax_id' => '1234567809'], $patron)->assertSessionHasErrors('tax_id');
        $this->http('POST', '/cariler', $base + ['tax_id' => '1234567808', 'risk_limit' => '25000', 'is_active' => '1'], $patron)->assertRedirect('/cariler/');
        $a = Db::one("SELECT * FROM accounts WHERE code = '120.99.001'");
        $this->assertSame('VKN', $a['tax_id_type']);
        $this->assertSame(25_000_00, (int) $a['risk_limit']);
        $this->http('POST', '/cariler', $base + ['tax_id' => ''], $patron)->assertSessionHasErrors('code');   // aynı kod
    }

    public function test_transfer_ve_sayim(): void
    {
        $patron = $this->user('patron');
        $p = Db::one("SELECT * FROM products WHERE code = 'CMN-0001'");
        $id = (int) $p['id'];
        $total = Product::stock($id);
        $this->http('POST', "/urunler/$id/transfer", ['from' => $this->wh(), 'to' => $this->warehouses['OSB'], 'qty' => '100', 'unit' => 'KG'], $patron)->assertSessionHas('ok');
        $this->assertSame(2_000, Product::stock($id, $this->warehouses['OSB']) - Product::stock($id, $this->warehouses['OSB'], '2026-01-01'));
        $this->assertSame($total, Product::stock($id));
        $this->http('POST', "/urunler/$id/sayim", ['warehouse_id' => $this->warehouses['OSB'], 'qty' => '0'], $patron)->assertSessionHas('ok');
        $this->assertSame(0, Product::stock($id, $this->warehouses['OSB']));
    }
}
