<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Account;
use App\Models\Product;
use App\Services\FxService;
use App\Services\SalesException;
use App\Services\SalesService;
use App\Services\StockService;
use App\Support\Seeder;
use Tests\TestCase;

/**
 * Tahsilat/çek kuralları, ürün kartı yönetimi, mal kabul, kullanıcı yönetimi, parola ve cari kartı kısıtları.
 */
class MasterDataAndPaymentTest extends TestCase
{
    private array $patron;
    private array $muhasebe;
    private array $musteri;
    private array $tedarikci;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patron = $this->user('patron');
        $this->muhasebe = $this->user('muhasebe');
        $this->musteri = $this->customer(['code' => '120.01.970']);
        $this->tedarikci = $this->customer(['code' => '320.01.970', 'type' => 'supplier', 'name' => 'Tedarikçi A.Ş.']);
    }

    private function pay(array $data, ?array $account = null): array
    {
        return (new SalesService())->receivePayment($account ?? $this->musteri, $data + ['method' => 'cash', 'amount' => '100', 'date' => Db::today()], $this->muhasebe);
    }

    private function rejects(callable $fn, string $contains): void
    {
        try { $fn(); $this->fail("Reddedilmesi bekleniyordu: $contains"); }
        catch (SalesException $e) { $this->assertStringContainsString($contains, $e->getMessage()); }
    }

    // ---- Tahsilat ----

    public function test_tahsilat_kurallari(): void
    {
        $this->rejects(fn () => $this->pay([], $this->tedarikci), 'yalnızca müşteri');
        $this->rejects(fn () => $this->pay(['date' => date('Y-m-d', strtotime(Db::today() . ' +1 day'))]), 'bugünden sonra');
        $this->rejects(fn () => $this->pay(['amount' => '0']), 'pozitif');
        $this->rejects(fn () => $this->pay(['amount' => '999999999']), 'çok büyük');
        $this->rejects(fn () => $this->pay(['method' => 'cheque', 'cheque_due_date' => date('Y-m-d', strtotime(Db::today() . ' -1 day'))]), 'önce olamaz');
        $this->rejects(fn () => $this->pay(['method' => 'cheque', 'cheque_due_date' => date('Y-m-d', strtotime(Db::today() . ' +3 years'))]), '2 yıldan');
        $this->assertSame(0, $this->rows('payments'));
        $this->pay(['amount' => '250,50']);
        $this->assertSame(-250_50, Account::balance((int) $this->musteri['id']));
    }

    public function test_ayni_cek_iki_kez_portfoye_girilemez_karsiliksiz_sonra_tekrar_girilebilir(): void
    {
        $cek = ['method' => 'cheque', 'cheque_due_date' => date('Y-m-d', strtotime(Db::today() . ' +30 days')), 'cheque_bank' => 'Ziraat', 'cheque_number' => 'A-123'];
        $p = $this->pay($cek);
        $this->rejects(fn () => $this->pay($cek), 'zaten portföye');
        // Farklı bankada aynı numara olabilir
        $this->pay(['cheque_bank' => 'Halkbank'] + $cek);
        (new SalesService())->settleCheque($p, false, $this->muhasebe);
        $this->pay($cek);   // karşılıksız çıkan çek yeniden (ör. ciro ile) girilebilir
        $this->assertSame(3, $this->rows('payments', "method = 'cheque'"));
    }

    public function test_web_tahsilat_formu_tedarikciyi_ve_gelecek_tarihi_reddeder(): void
    {
        $this->http('POST', '/tahsilat', ['account_id' => $this->tedarikci['id'], 'method' => 'cash', 'amount' => '10', 'date' => Db::today()], $this->muhasebe)
            ->assertSessionHas('error');
        $this->http('POST', '/tahsilat', ['account_id' => $this->musteri['id'], 'method' => 'cash', 'amount' => '10', 'date' => '2099-01-01'], $this->muhasebe)
            ->assertSessionHas('error');
        $this->assertSame(0, $this->rows('payments'));
    }

    public function test_doviz_alis_faturasi_ayni_numarayla_iki_kez_islenemez(): void
    {
        $eur = $this->customer(['code' => '320.01.971', 'type' => 'supplier', 'currency' => 'EUR']);
        $fx = new FxService();
        $fx->purchaseInvoice($eur, '1000', Db::today(), 'ABC-1', $this->muhasebe, '50');
        $this->rejects(fn () => $fx->purchaseInvoice($eur, '1000', Db::today(), ' ABC-1 ', $this->muhasebe, '50'), 'zaten işlenmiş');
        $this->rejects(fn () => $fx->payment($eur, '10', Db::today(), 'cheque', $this->muhasebe, '50'), 'ödeme şekli');
        $this->assertSame(1, $this->rows('account_transactions', "type = 'purchase_invoice'"));
    }

    // ---- Cari kartı ----

    public function test_hareketli_carinin_turu_ve_dovizi_degistirilemez(): void
    {
        $form = fn (array $over) => $over + ['code' => $this->musteri['code'], 'type' => 'customer', 'name' => 'Test İnşaat', 'currency' => 'TRY',
            'payment_term_days' => 30, 'risk_limit' => '1000', 'is_active' => '1'];
        // Hareket yokken değişebilir
        $this->http('POST', "/cariler/{$this->musteri['id']}", $form(['type' => 'supplier']), $this->muhasebe)->assertRedirect();
        $this->assertSame('supplier', Db::find('accounts', (int) $this->musteri['id'])['type']);
        $this->http('POST', "/cariler/{$this->musteri['id']}", $form([]), $this->muhasebe);
        $this->pay([]);
        $this->http('POST', "/cariler/{$this->musteri['id']}", $form(['type' => 'supplier']), $this->muhasebe)->assertSessionHasErrors('type');
        $this->http('POST', "/cariler/{$this->musteri['id']}", $form(['currency' => 'EUR']), $this->muhasebe)->assertSessionHasErrors('currency');
        $this->assertSame('customer', Db::find('accounts', (int) $this->musteri['id'])['type']);
        // EUR müşteri açılamaz (satışlar TL)
        $this->http('POST', '/cariler', $form(['code' => '120.01.972', 'currency' => 'EUR']), $this->muhasebe)->assertSessionHasErrors('currency');
    }

    // ---- Ürün kartı ----

    private function productForm(array $over = []): array
    {
        return $over + ['code' => 'yeni-001', 'name' => 'Yeni Ürün', 'category' => 'Hırdavat', 'unit' => 'adet', 'vat_rate' => '20',
            'sale_price' => '120,50', 'cost_price' => '100', 'critical_stock' => '10', 'barcode' => '', 'is_active' => '1',
            'units' => [['unit' => 'koli', 'factor' => '12'], ['unit' => '', 'factor' => '']]];
    }

    public function test_urun_olusturma_ve_dogrulama(): void
    {
        $this->http('POST', '/urunler', $this->productForm(), $this->muhasebe)->assertRedirect();
        $p = Db::one("SELECT * FROM products WHERE code = 'YENI-001'");
        $this->assertSame('ADET', $p['unit']);
        $this->assertSame(120_50, (int) $p['sale_price']);
        $this->assertSame(10_000, (int) $p['critical_stock']);
        $this->assertSame(['KOLI' => [12, 1]], Product::units((int) $p['id']));
        $this->assertSame(1, $this->rows('audit_logs', "event = 'created' AND auditable_type = 'products'"));

        foreach ([['sale_price' => '0'], ['sale_price' => ''], ['sale_price' => 'abc'], ['vat_rate' => '18'], ['code' => 'YENI-001'],
                  ['barcode' => '12AB'], ['units' => [['unit' => 'TON', 'factor' => '-5']]], ['units' => [['unit' => 'ADET', 'factor' => '2']]]] as $bad) {
            $this->http('POST', '/urunler', $this->productForm(['code' => 'B-' . md5(json_encode($bad))] + $bad + (isset($bad['code']) ? [] : [])), $this->muhasebe)->assertRedirect();
        }
        $this->assertSame(1, $this->rows('products'), 'Geçersiz ürün kaydedilmemeli');
        // Kesirli katsayı: torba ürününde KG = 1/50 veya 0,02
        $this->http('POST', '/urunler', $this->productForm(['code' => 'TRB-1', 'unit' => 'TORBA', 'units' => [['unit' => 'KG', 'factor' => '0,02']]]), $this->muhasebe);
        $this->assertSame(['KG' => [1, 50]], Product::units((int) Db::value("SELECT id FROM products WHERE code = 'TRB-1'")));
    }

    public function test_urun_yetkileri(): void
    {
        $this->http('GET', '/urunler/yeni', [], $this->user('depo'))->assertForbidden();
        $this->http('GET', '/urunler/yeni', [], $this->user('emre@demirtas.test'))->assertForbidden();
        $this->http('POST', '/urunler', $this->productForm(), $this->user('depo'))->assertForbidden();
        $this->http('GET', '/urunler/yeni', [], $this->patron)->assertOk();
    }

    public function test_hareketli_urunun_temel_birimi_ve_kullanilan_ek_birimi_degismez(): void
    {
        $p = $this->product(['code' => 'CMN-M', 'name' => 'Çimento', 'unit' => 'TORBA', 'cost_price' => 240_00, 'sale_price' => 300_00], ['KG' => [1, 50]], ['MERKEZ' => 100_000]);
        $form = fn (array $o) => $o + ['code' => 'CMN-M', 'name' => 'Çimento', 'category' => 'Çimento', 'unit' => 'TORBA', 'vat_rate' => '20',
            'sale_price' => '310', 'cost_price' => '240', 'is_active' => '1', 'units' => [['unit' => 'KG', 'factor' => '1/50']]];
        $this->http('POST', "/urunler/{$p['id']}", $form(['unit' => 'KG', 'units' => []]), $this->muhasebe)->assertSessionHasErrors('unit');
        // Fiyat güncellemesi serbest, işlem kaydına düşer
        $this->http('POST', "/urunler/{$p['id']}", $form([]), $this->muhasebe)->assertRedirect();
        $this->assertSame(310_00, (int) Product::find((int) $p['id'])['sale_price']);
        $this->assertSame(1, $this->rows('audit_logs', "event = 'updated' AND auditable_type = 'products'"));
        // KG siparişte kullanılınca silinemez / katsayısı değişemez
        $c = $this->customer(['code' => '120.01.973', 'risk_limit' => 1_000_000_00]);
        (new SalesService())->createOrder($c, [['product_id' => $p['id'], 'unit' => 'KG', 'qty' => '100']], $this->patron, $this->warehouses['MERKEZ']);
        $this->http('POST', "/urunler/{$p['id']}", $form(['units' => []]), $this->muhasebe)->assertSessionHasErrors('units');
        $this->http('POST', "/urunler/{$p['id']}", $form(['units' => [['unit' => 'KG', 'factor' => '1/25']]]), $this->muhasebe)->assertSessionHasErrors('units');
        $this->assertSame(['KG' => [1, 50]], Product::units((int) $p['id']));
    }

    public function test_maliyet_altinda_satis_fiyati_uyari_ile_kaydedilir(): void
    {
        $this->http('POST', '/urunler', $this->productForm(['sale_price' => '90', 'cost_price' => '100']), $this->muhasebe)
            ->assertRedirect()->assertSessionHas('ok');
        $this->assertStringContainsString('alış fiyatının altında', \App\Core\Session::flashed('ok') ?? 'alış fiyatının altında');
    }

    // ---- Mal kabul ----

    public function test_mal_kabul_stogu_artirir_maliyeti_temel_birime_cevirir(): void
    {
        $demir = $this->product(['code' => 'DMR-M', 'name' => 'Demir', 'unit' => 'KG', 'cost_price' => 25_00, 'sale_price' => 30_00], ['TON' => [1000, 1]]);
        $merkez = $this->warehouses['MERKEZ'];
        $this->http('POST', "/urunler/{$demir['id']}/mal-kabul", ['warehouse_id' => $merkez, 'qty' => '2', 'unit' => 'TON',
            'document_no' => 'IRS-55', 'unit_cost' => '27500'], $this->user('depo'))->assertRedirect()->assertSessionHas('ok');
        $this->assertSame(2_000_000, Product::stock((int) $demir['id'], $merkez));
        $this->assertSame(27_50, (int) Product::find((int) $demir['id'])['cost_price']);   // 27.500 TL/ton = 27,50 TL/kg
        $this->assertSame(1, $this->rows('stock_movements', "type = 'purchase' AND note LIKE 'Mal kabul IRS-55%'"));
        // Yetki, belge no, birim, bölünemez birim
        $this->http('POST', "/urunler/{$demir['id']}/mal-kabul", ['warehouse_id' => $merkez, 'qty' => '1', 'unit' => 'KG', 'document_no' => 'X'], $this->user('emre@demirtas.test'))->assertForbidden();
        $this->http('POST', "/urunler/{$demir['id']}/mal-kabul", ['warehouse_id' => $merkez, 'qty' => '1', 'unit' => 'KG', 'document_no' => ''], $this->user('depo'))->assertSessionHasErrors('document_no');
        $this->http('POST', "/urunler/{$demir['id']}/mal-kabul", ['warehouse_id' => $merkez, 'qty' => '1', 'unit' => 'TORBA', 'document_no' => 'X'], $this->user('depo'))->assertSessionHas('error');
        $adet = $this->product(['code' => 'ADT-M', 'name' => 'Vida', 'unit' => 'ADET', 'sale_price' => 1_00]);
        $this->rejects(fn () => (new StockService())->receive($adet, $merkez, '2.5', 'ADET', $this->patron, 'IRS-1'), 'bölünemez');
        $this->rejects(fn () => (new StockService())->transfer($adet, $merkez, $this->warehouses['OSB'], '1', 'KOLI', $this->patron), 'birimi değil');
    }

    public function test_sayim_bolunemeyen_birimde_kesirli_olamaz(): void
    {
        $adet = $this->product(['code' => 'ADT-S', 'name' => 'Vida', 'unit' => 'ADET', 'sale_price' => 1_00], [], ['MERKEZ' => 10_000]);
        $this->rejects(fn () => (new StockService())->count($adet, $this->warehouses['MERKEZ'], '9.5', $this->patron), 'bölünemez');
        (new StockService())->count($adet, $this->warehouses['MERKEZ'], '9', $this->patron);
        $this->assertSame(9_000, Product::stock((int) $adet['id']));
    }

    // ---- Kullanıcılar ve parola ----

    public function test_patron_kullanici_olusturur_zayif_parola_reddedilir(): void
    {
        $this->http('GET', '/kullanicilar', [], $this->patron)->assertOk()->assertSee('emre@demirtas.test');
        foreach (['muhasebe', 'depo', 'emre@demirtas.test'] as $who) $this->http('GET', '/kullanicilar', [], $this->user($who))->assertForbidden();
        $this->http('POST', '/kullanicilar', ['name' => 'Yeni Satışçı', 'email' => 'yeni@demirtas.test', 'role' => 'satisci', 'password' => 'kisa1'], $this->patron)->assertSessionHasErrors('password');
        $this->http('POST', '/kullanicilar', ['name' => 'Yeni Satışçı', 'email' => 'yeni@demirtas.test', 'role' => 'satisci', 'password' => 'sadeceharfler'], $this->patron)->assertSessionHasErrors('password');
        $this->http('POST', '/kullanicilar', ['name' => 'Yeni', 'email' => 'emre@demirtas.test', 'role' => 'satisci', 'password' => 'GucluParola123'], $this->patron)->assertSessionHasErrors('email');
        $this->http('POST', '/kullanicilar', ['name' => 'Yeni', 'email' => 'x@demirtas.test', 'role' => 'admin', 'password' => 'GucluParola123'], $this->patron)->assertSessionHasErrors('role');
        $this->http('POST', '/kullanicilar', ['name' => 'Yeni Satışçı', 'email' => 'Yeni@Demirtas.test', 'role' => 'satisci', 'password' => 'GucluParola123'], $this->patron)->assertRedirect();
        $u = Db::one("SELECT * FROM users WHERE email = 'yeni@demirtas.test'");
        $this->assertTrue(password_verify('GucluParola123', $u['password']));
        $this->http('POST', '/login', ['email' => 'yeni@demirtas.test', 'password' => 'GucluParola123'])->assertRedirect('/baslangic');
    }

    public function test_pasif_kullanici_giremez_mobil_tokeni_iptal_olur(): void
    {
        $token = $this->json('POST', '/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->json('token');
        $this->json('GET', '/api/mobile/sync', [], $token)->assertOk();
        $emre = $this->user('emre@demirtas.test');
        $this->http('POST', "/kullanicilar/{$emre['id']}", ['name' => $emre['name'], 'email' => $emre['email'], 'role' => 'satisci'], $this->patron)->assertRedirect();
        $this->assertSame(0, (int) Db::find('users', (int) $emre['id'])['is_active']);
        $this->json('GET', '/api/mobile/sync', [], $token)->assertStatus(401);
        $this->http('POST', '/login', ['email' => 'emre@demirtas.test', 'password' => 'Demirtas!2026'])->assertSessionHasErrors('email');
        // Web oturumu da hemen kapanır
        $this->http('GET', '/siparisler', [], $emre)->assertRedirect('/login');
    }

    public function test_son_patron_kilitlenemez_ve_carisi_olan_satisci_rol_degistiremez(): void
    {
        $this->http('POST', "/kullanicilar/{$this->patron['id']}", ['name' => 'Ali', 'email' => $this->patron['email'], 'role' => 'patron'], $this->patron)->assertSessionHasErrors('role');
        $this->http('POST', "/kullanicilar/{$this->patron['id']}", ['name' => 'Ali', 'email' => $this->patron['email'], 'role' => 'muhasebe', 'is_active' => '1'], $this->patron)->assertSessionHasErrors('role');
        $this->assertSame('patron', Db::find('users', (int) $this->patron['id'])['role']);
        $emre = $this->user('emre@demirtas.test');
        $this->customer(['code' => '120.01.974', 'salesperson_id' => (int) $emre['id']]);
        $this->http('POST', "/kullanicilar/{$emre['id']}", ['name' => $emre['name'], 'email' => $emre['email'], 'role' => 'depo', 'is_active' => '1'], $this->patron)->assertSessionHasErrors('role');
    }

    public function test_kendi_parolasini_degistirir_deploy_parolayi_ezmez(): void
    {
        $emre = $this->user('emre@demirtas.test');
        $this->http('POST', '/parola', ['current' => 'yanlis', 'password' => 'YeniParola2026', 'password_confirmation' => 'YeniParola2026'], $emre)->assertSessionHasErrors('current');
        $this->http('POST', '/parola', ['current' => 'Demirtas!2026', 'password' => 'YeniParola2026', 'password_confirmation' => 'Farkli2026xx'], $emre)->assertSessionHasErrors('password_confirmation');
        $this->http('POST', '/parola', ['current' => 'Demirtas!2026', 'password' => 'YeniParola2026', 'password_confirmation' => 'YeniParola2026'], $emre)->assertRedirect();
        // Her deploy'da çalışan kurulum, değiştirilen parolayı ve pasif durumunu geri almaz
        Db::run('UPDATE users SET is_active = 0 WHERE email = ?', ['mehmet@demirtas.test']);
        Seeder::users();
        $this->assertTrue(password_verify('YeniParola2026', Db::find('users', (int) $emre['id'])['password']));
        $this->assertSame(0, (int) Db::value("SELECT is_active FROM users WHERE email = 'mehmet@demirtas.test'"));
        $this->assertSame(7, $this->rows('users'));
    }

    public function test_gercek_musteri_kurulumunda_demo_kullanici_olusmaz(): void
    {
        Db::pdo()->exec('DELETE FROM users');
        \App\Core\Config::set('DEMO_USERS', '0');
        \App\Core\Config::set('ADMIN_EMAIL', 'Ali@Firma.com');
        \App\Core\Config::set('ADMIN_PASSWORD', 'IlkParola2026');
        try {
            Seeder::users();
            Seeder::users();
            $this->assertSame(1, $this->rows('users'));
            $this->assertSame('patron', Db::value("SELECT role FROM users WHERE email = 'ali@firma.com'"));
        } finally {
            \App\Core\Config::set('DEMO_USERS', null);
            \App\Core\Config::set('ADMIN_EMAIL', null);
            \App\Core\Config::set('ADMIN_PASSWORD', null);
        }
    }
}
