<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\LegacyImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        app(LegacyImportService::class)->run(base_path('database/data/demirtas_eski_kayitlar.xlsx'), '1.000000');
    }

    private function token(string $email = 'emre@demirtas.test'): string
    {
        return $this->postJson('/api/mobile/login', ['email' => $email, 'password' => 'Demirtas!2026', 'device_name' => 'test'])->assertOk()->json('token');
    }

    private function orderPayload(Account $acc, string $uuid, int $qty = 2): array
    {
        return ['client_uuid' => $uuid, 'account_id' => $acc->id, 'warehouse_id' => Warehouse::where('code', 'MERKEZ')->value('id'),
            'lines' => [['product_id' => Product::where('code', 'CMN-0001')->value('id'), 'unit' => 'TORBA', 'qty' => (string) $qty]],
            'created_offline_at' => '2026-11-29T10:15:00+03:00'];
    }

    public function test_giris_hatali_parola_ve_yetkisiz_rol(): void
    {
        $this->postJson('/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'x', 'device_name' => 't'])->assertStatus(422);
        $this->postJson('/api/mobile/login', ['email' => 'depo@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->assertForbidden();
        $this->getJson('/api/mobile/sync')->assertUnauthorized();
    }

    public function test_senkron_sadece_kendi_carileri_bakiye_ve_risk_ile(): void
    {
        $emre = User::where('email', 'emre@demirtas.test')->first();
        $res = $this->withToken($this->token())->getJson('/api/mobile/sync')->assertOk();
        $ids = collect($res->json('customers'))->pluck('id');
        $this->assertSame(Account::where('salesperson_id', $emre->id)->where('type', 'customer')->where('is_active', true)->count(), $ids->count());
        $this->assertSame(0, Account::whereIn('id', $ids)->where('salesperson_id', '!=', $emre->id)->count());
        $c = collect($res->json('customers'))->first();
        $this->assertSame(Account::find($c['id'])->balance(), $c['balance']);
        $this->assertNotEmpty($res->json('products'));
        $demir = collect($res->json('products'))->firstWhere('code', 'DMR-0001');
        $this->assertSame([['unit' => 'TON', 'num' => 1000, 'den' => 1]], $demir['units']);
    }

    public function test_ayni_siparis_iki_kez_gonderilirse_tek_kayit(): void
    {
        $emre = User::where('email', 'emre@demirtas.test')->first();
        $acc = Account::where('salesperson_id', $emre->id)->where('risk_unlimited', true)->where('sales_blocked', false)->where('is_active', true)->firstOrFail();
        $t = $this->token();
        $uuid = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
        $first = $this->withToken($t)->postJson('/api/mobile/orders', $this->orderPayload($acc, $uuid))->assertCreated();
        // Bağlantı koptu, uygulama cevabı alamadı ve yeniden gönderdi:
        $second = $this->withToken($t)->postJson('/api/mobile/orders', $this->orderPayload($acc, $uuid))->assertOk();
        $this->assertTrue($second->json('duplicate'));
        $this->assertSame($first->json('order.number'), $second->json('order.number'));
        $this->assertSame(1, DB::table('orders')->where('client_uuid', $uuid)->count());
        $this->assertSame('mobile', DB::table('orders')->value('source'));
        $this->assertStringContainsString('çevrimdışı girildi', DB::table('orders')->value('note'));
    }

    public function test_risk_limiti_asan_mobil_siparis_onaya_duser_ve_fiyat_degistirilemez(): void
    {
        $emre = User::where('email', 'emre@demirtas.test')->first();
        $acc = Account::where('salesperson_id', $emre->id)->where('risk_unlimited', false)->where('sales_blocked', false)->where('is_active', true)->firstOrFail();
        $acc->update(['risk_limit' => 1_000_00]);                                      // 1.000 TL limit
        $p = $this->orderPayload($acc, '3f2504e0-4f89-41d3-9a0c-0305e82c3302', 5);
        $p['lines'][0]['unit_price'] = '0.01';
        $res = $this->withToken($this->token())->postJson('/api/mobile/orders', $p)->assertCreated();
        $this->assertSame('pending_approval', $res->json('order.status'));
        $this->assertStringContainsString('Risk limiti', $res->json('order.approval_reason'));
        $this->assertSame(31003, DB::table('order_lines')->value('unit_price'));        // liste fiyatı 310,03
    }

    public function test_baska_satiscinin_carisine_ve_bloke_cariye_siparis_girilemez(): void
    {
        $emre = User::where('email', 'emre@demirtas.test')->first();
        $other = Account::where('type', 'customer')->whereNotNull('salesperson_id')->where('salesperson_id', '!=', $emre->id)->first();
        $t = $this->token();
        $this->withToken($t)->postJson('/api/mobile/orders', $this->orderPayload($other, '3f2504e0-4f89-41d3-9a0c-0305e82c3303'))->assertNotFound();

        $blocked = Account::where('sales_blocked', true)->first();
        $blocked->update(['salesperson_id' => $emre->id]);
        $this->withToken($t)->postJson('/api/mobile/orders', $this->orderPayload($blocked, '3f2504e0-4f89-41d3-9a0c-0305e82c3304'))
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'BLOKE'));
        $this->assertSame(0, DB::table('orders')->count());
    }
}
