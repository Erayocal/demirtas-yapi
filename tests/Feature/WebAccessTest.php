<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LegacyImportService;
use App\Services\SalesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WebAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $file = base_path('database/data/demirtas_eski_kayitlar.xlsx');
        if (!is_file($file)) $this->markTestSkipped('Kaynak Excel yok');
        app(LegacyImportService::class)->run($file, '1.000000');
    }

    private function wh(): int
    {
        return (int) Warehouse::where('code', 'MERKEZ')->value('id');
    }

    private function user(string $role): User
    {
        return User::where('role', $role)->first();
    }

    public function test_misafir_girise_yonlendirilir(): void
    {
        $this->get('/cariler')->assertRedirect('/login');
    }

    public function test_giris_ve_hatali_parola(): void
    {
        $this->post('/login', ['email' => 'patron@demirtas.test', 'password' => 'yanlis'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => 'patron@demirtas.test', 'password' => 'Demirtas!2026'])->assertRedirect(route('home'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('audit_logs', ['event' => 'login_failed']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'login']);
    }

    public function test_patron_tum_ekranlari_acar(): void
    {
        $this->actingAs($this->user('patron'));
        $acc = Account::where('type', 'customer')->first();
        $prod = Product::first();
        foreach (['/panel', '/cariler', "/cariler/{$acc->id}", '/raporlar/yaslandirma', '/urunler', "/urunler/{$prod->id}",
                     '/stok/kritik', '/siparisler', '/siparisler/yeni', '/onaylar', '/faturalar', '/tahsilat/yeni', '/cekler', '/kurlar', '/islem-kaydi', '/aktarim-raporu', '/aktarim-raporu?durum=BİRLEŞTİRİLDİ'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/aktarim-raporu.xlsx')->assertOk()->assertDownload('aktarim_raporu.xlsx');
        $this->get("/cariler/{$acc->id}/ekstre.pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_yetkisiz_erisim_sunucuda_403(): void
    {
        $this->actingAs($this->user('depo'));
        $this->get('/cariler')->assertForbidden();
        $this->get('/panel')->assertForbidden();
        $this->get('/faturalar')->assertForbidden();
        $this->post('/tahsilat', [])->assertForbidden();
        $this->get('/siparisler')->assertOk();
        $this->get('/stok/kritik')->assertOk();

        $acc = Account::where('type', 'customer')->where('risk_unlimited', true)->where('sales_blocked', false)->where('is_active', true)->first();
        $order = app(SalesService::class)->createOrder($acc, [['product_id' => Product::where('code', 'CMN-0001')->value('id'), 'qty' => 1]], $this->user('patron'), $this->wh());

        $this->actingAs($this->user('satisci'));
        $this->get('/panel')->assertForbidden();
        $this->get('/islem-kaydi')->assertForbidden();
        $this->get('/raporlar/yaslandirma')->assertForbidden();
        $this->post("/siparisler/{$order->id}/onay", ['karar' => 'onay'])->assertForbidden();
        $this->post("/siparisler/{$order->id}/fatura")->assertForbidden();
        $this->post("/siparisler/{$order->id}/sevk", ['warehouse_id' => $this->wh(), 'qty' => []])->assertForbidden();

        $this->actingAs($this->user('muhasebe'));
        $this->get('/onaylar')->assertForbidden();
        $this->get('/raporlar/yaslandirma')->assertOk();
    }

    public function test_satisci_baska_satiscinin_carisini_goremez(): void
    {
        $emre = User::where('email', 'emre@demirtas.test')->first();
        $other = Account::where('type', 'customer')->where('salesperson_id', '!=', $emre->id)->whereNotNull('salesperson_id')->first();
        $own = Account::where('salesperson_id', $emre->id)->first();
        $this->actingAs($emre);
        $this->get("/cariler/{$other->id}")->assertForbidden();
        $this->get("/cariler/{$own->id}")->assertOk();
        $this->get('/cariler')->assertOk()->assertDontSee($other->name)->assertSee($own->name);
    }

    public function test_csrf_tokensiz_istek_reddedilir(): void
    {
        // Testlerde CSRF varsayılan olarak kapalıdır; burada gerçek davranışı doğrulamak için açıyoruz
        $this->withMiddleware()->actingAs($this->user('patron'));
        $this->app->instance('env', 'production');
        $res = $this->call('POST', '/tahsilat', ['account_id' => Account::value('id'), 'method' => 'cash', 'amount' => '10', 'date' => '2026-11-29']);
        $this->assertSame(419, $res->getStatusCode());
    }

    public function test_xss_kacislanir(): void
    {
        $this->actingAs($this->user('patron'));
        $acc = Account::where('type', 'customer')->first();
        $acc->update(['name' => '<script>alert(1)</script> Kötü Firma']);
        $this->get("/cariler/{$acc->id}")->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_web_uzerinden_siparis_sevk_fatura(): void
    {
        $patron = $this->user('patron');
        $this->actingAs($patron);
        $acc = Account::where('type', 'customer')->where('risk_unlimited', true)->where('sales_blocked', false)->where('is_active', true)->first();
        $prod = Product::where('code', 'CMN-0001')->first();
        $this->post('/siparisler', [
            'account_id' => $acc->id, 'warehouse_id' => $this->wh(), 'client_uuid' => '11111111-2222-4333-8444-555555555555',
            'lines' => [['product_id' => $prod->id, 'unit' => 'TORBA', 'qty' => '10', 'discount_pct' => '5']],
            'general_discount_type' => 'pct', 'general_discount_value' => '2',
        ])->assertRedirect();
        $order = Order::firstOrFail();
        $this->assertSame('approved', $order->status);

        $before = $prod->stock($this->wh());
        $this->post("/siparisler/{$order->id}/sevk", ['warehouse_id' => $this->wh(), 'qty' => [$order->lines[0]->id => '4']])->assertSessionHas('ok');
        $this->assertSame($before - 4000, $prod->stock($this->wh()));
        $this->post("/siparisler/{$order->id}/fatura", ['tumunu_sevk_et' => 1])->assertRedirect();
        $this->assertSame(2, DB::table('dispatches')->count());
        $this->assertSame(1, DB::table('invoices')->count());
        $this->assertSame($before - 10000, $prod->stock($this->wh()));
        $this->get('/faturalar/' . \App\Models\Invoice::value('id'))->assertOk()->assertSee('DMR2026');
    }

    public function test_is_kurali_hatasi_kullaniciya_mesaj_olarak_doner(): void
    {
        $this->actingAs($this->user('patron'));
        $blocked = Account::where('sales_blocked', true)->first();
        $prod = Product::where('code', 'CMN-0001')->first();
        $this->from('/siparisler/yeni')->post('/siparisler', [
            'account_id' => $blocked->id, 'warehouse_id' => $this->wh(),
            'lines' => [['product_id' => $prod->id, 'unit' => 'TORBA', 'qty' => '1']],
        ])->assertRedirect('/siparisler/yeni')->assertSessionHas('error');
    }
}
