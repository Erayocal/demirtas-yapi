<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Account;
use App\Services\LegacyImportService;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new LegacyImportService())->run(dirname(__DIR__, 2) . '/database/data/demirtas_eski_kayitlar.xlsx', '1.000000');
    }

    private function token(string $email = 'emre@demirtas.test'): string
    {
        return $this->json('POST', '/api/mobile/login', ['email' => $email, 'password' => 'Demirtas!2026', 'device_name' => 'test'])->assertOk()->json('token');
    }

    private function emreId(): int { return (int) $this->user('emre@demirtas.test')['id']; }

    private function orderPayload(array $acc, string $uuid, int $qty = 2): array
    {
        return ['client_uuid' => $uuid, 'account_id' => (int) $acc['id'], 'warehouse_id' => $this->warehouses['MERKEZ'],
            'lines' => [['product_id' => (int) Db::value("SELECT id FROM products WHERE code = 'CMN-0001'"), 'unit' => 'TORBA', 'qty' => (string) $qty]],
            'created_offline_at' => '2026-11-29T10:15:00+03:00'];
    }

    public function test_giris_hatali_parola_ve_yetkisiz_rol(): void
    {
        $this->json('POST', '/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'x', 'device_name' => 't'])->assertStatus(422);
        $this->json('POST', '/api/mobile/login', ['email' => 'depo@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->assertForbidden();
        $this->json('GET', '/api/mobile/sync')->assertStatus(401);
        $this->json('GET', '/api/mobile/sync', [], '999|sahte')->assertStatus(401);
    }

    public function test_token_veritabaninda_acik_metin_saklanmaz_ve_cikista_silinir(): void
    {
        $t = $this->token();
        [, $plain] = explode('|', $t);
        $this->assertSame(0, $this->rows('api_tokens', 'token = ?', [$plain]));
        $this->assertSame(1, $this->rows('api_tokens', 'token = ?', [hash('sha256', $plain)]));
        $this->json('POST', '/api/mobile/logout', [], $t)->assertOk();
        $this->json('GET', '/api/mobile/sync', [], $t)->assertStatus(401);
    }

    public function test_senkron_sadece_kendi_carileri_bakiye_ve_risk_ile(): void
    {
        $res = $this->json('GET', '/api/mobile/sync', [], $this->token())->assertOk();
        $ids = array_column($res->json('customers'), 'id');
        $this->assertSame($this->rows('accounts', "salesperson_id = ? AND type = 'customer' AND is_active = 1", [$this->emreId()]), count($ids));
        $this->assertSame(0, $this->rows('accounts', 'id IN (' . Db::marks($ids) . ') AND salesperson_id <> ?', [...$ids, $this->emreId()]));
        $c = $res->json('customers')[0];
        $this->assertSame(Account::balance($c['id']), $c['balance']);
        $this->assertIsBool($c['risk_unlimited']);
        $this->assertNotEmpty($res->json('products'));
        $demir = array_values(array_filter($res->json('products'), fn ($p) => $p['code'] === 'DMR-0001'))[0];
        $this->assertSame([['unit' => 'TON', 'num' => 1000, 'den' => 1]], $demir['units']);
    }

    public function test_ayni_siparis_iki_kez_gonderilirse_tek_kayit(): void
    {
        $acc = Db::one("SELECT * FROM accounts WHERE salesperson_id = ? AND risk_unlimited = 1 AND sales_blocked = 0 AND is_active = 1 LIMIT 1", [$this->emreId()]);
        $t = $this->token();
        $uuid = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
        $first = $this->json('POST', '/api/mobile/orders', $this->orderPayload($acc, $uuid), $t)->assertStatus(201);
        // Bağlantı koptu, uygulama cevabı alamadı ve yeniden gönderdi:
        $second = $this->json('POST', '/api/mobile/orders', $this->orderPayload($acc, $uuid), $t)->assertOk();
        $this->assertTrue($second->json('duplicate'));
        $this->assertSame($first->json('order.number'), $second->json('order.number'));
        $this->assertSame(1, $this->rows('orders', 'client_uuid = ?', [$uuid]));
        $this->assertSame('mobile', Db::value('SELECT source FROM orders LIMIT 1'));
        $this->assertStringContainsString('çevrimdışı girildi', Db::value('SELECT note FROM orders LIMIT 1'));
    }

    public function test_risk_limiti_asan_mobil_siparis_onaya_duser_ve_fiyat_degistirilemez(): void
    {
        $acc = Db::one("SELECT * FROM accounts WHERE salesperson_id = ? AND risk_unlimited = 0 AND sales_blocked = 0 AND is_active = 1 LIMIT 1", [$this->emreId()]);
        $acc = Db::update('accounts', (int) $acc['id'], ['risk_limit' => 1_000_00]);   // 1.000 TL limit
        $p = $this->orderPayload($acc, '3f2504e0-4f89-41d3-9a0c-0305e82c3302', 5);
        $p['lines'][0]['unit_price'] = '0.01';
        $res = $this->json('POST', '/api/mobile/orders', $p, $this->token())->assertStatus(201);
        $this->assertSame('pending_approval', $res->json('order.status'));
        $this->assertStringContainsString('Risk limiti', $res->json('order.approval_reason'));
        $this->assertSame(31003, (int) Db::value('SELECT unit_price FROM order_lines LIMIT 1'));   // liste fiyatı 310,03
    }

    public function test_baska_satiscinin_carisine_ve_bloke_cariye_siparis_girilemez(): void
    {
        $other = Db::one('SELECT * FROM accounts WHERE type = \'customer\' AND salesperson_id IS NOT NULL AND salesperson_id <> ? LIMIT 1', [$this->emreId()]);
        $t = $this->token();
        $this->json('POST', '/api/mobile/orders', $this->orderPayload($other, '3f2504e0-4f89-41d3-9a0c-0305e82c3303'), $t)->assertNotFound();
        $blocked = Db::one('SELECT * FROM accounts WHERE sales_blocked = 1 LIMIT 1');
        $blocked = Db::update('accounts', (int) $blocked['id'], ['salesperson_id' => $this->emreId()]);
        $res = $this->json('POST', '/api/mobile/orders', $this->orderPayload($blocked, '3f2504e0-4f89-41d3-9a0c-0305e82c3304'), $t)->assertStatus(422);
        $this->assertStringContainsString('BLOKE', $res->json('message'));
        $this->assertSame(0, $this->rows('orders'));
    }

    public function test_hatali_satir_dogrulamasi(): void
    {
        $acc = Db::one("SELECT * FROM accounts WHERE salesperson_id = ? AND is_active = 1 LIMIT 1", [$this->emreId()]);
        $p = $this->orderPayload($acc, '3f2504e0-4f89-41d3-9a0c-0305e82c3305');
        $p['lines'][0]['qty'] = '-3';
        $this->json('POST', '/api/mobile/orders', $p, $this->token())->assertStatus(422);
        $this->assertSame(0, $this->rows('orders'));
    }
}
