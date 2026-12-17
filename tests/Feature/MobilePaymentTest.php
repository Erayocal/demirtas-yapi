<?php

namespace Tests\Feature;

use App\Core\Db;
use App\Models\Account;
use Tests\TestCase;

/** Sahada mobil tahsilat: yetki, çift kayıt koruması, kurallar. */
class MobilePaymentTest extends TestCase
{
    private array $own;
    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->own = $this->customer(['code' => '120.02.001', 'salesperson_id' => (int) $this->user('emre@demirtas.test')['id']]);
        $this->other = $this->customer(['code' => '120.02.002', 'salesperson_id' => (int) $this->user('mehmet@demirtas.test')['id']]);
    }

    private function token(string $email = 'emre@demirtas.test'): string
    {
        return $this->json('POST', '/api/mobile/login', ['email' => $email, 'password' => 'Demirtas!2026', 'device_name' => 't'])->json('token');
    }

    private function body(array $o = []): array
    {
        return $o + ['client_uuid' => uuid4(), 'account_id' => $this->own['id'], 'method' => 'cash', 'amount' => '1250,50', 'created_offline_at' => '2026-12-17T09:00:00+03:00'];
    }

    public function test_nakit_tahsilat_kaydedilir_tekrar_gonderimde_cift_kayit_olmaz(): void
    {
        $t = $this->token();
        $b = $this->body();
        $r = $this->json('POST', '/api/mobile/payments', $b, $t)->assertStatus(201);
        $this->assertSame(1_250_50, $r->json('payment.amount'));
        $this->assertStringStartsWith('THS-', $r->json('payment.number'));
        // Cevap kayboldu, uygulama aynı uuid ile tekrar gönderdi
        $this->json('POST', '/api/mobile/payments', $b, $t)->assertOk();
        $this->assertSame(1, $this->rows('payments'));
        $this->assertSame(-1_250_50, Account::balance((int) $this->own['id']));
        $p = Db::one('SELECT * FROM payments');
        $this->assertStringContainsString('saha tahsilatı: Emre Doğan', $p['description']);
        $this->assertSame(Db::today(), $p['date']);
    }

    public function test_cek_tahsilati_portfoye_girer(): void
    {
        $this->json('POST', '/api/mobile/payments', $this->body(['method' => 'cheque', 'cheque_number' => 'X-9', 'cheque_bank' => 'Ziraat',
            'cheque_due_date' => date('Y-m-d', strtotime(Db::today() . ' +30 days'))]), $this->token())->assertStatus(201);
        $this->assertSame('portfolio', Db::value("SELECT cheque_status FROM payments WHERE cheque_number = 'X-9'"));
        $this->json('POST', '/api/mobile/payments', $this->body(['method' => 'cheque', 'cheque_due_date' => date('Y-m-d', strtotime(Db::today() . ' +30 days'))]), $this->token())->assertStatus(422);
    }

    public function test_baskasinin_carisi_gecersiz_tutar_ve_yetkiler(): void
    {
        $t = $this->token();
        $this->json('POST', '/api/mobile/payments', $this->body(['account_id' => $this->other['id']]), $t)->assertStatus(404);
        foreach (['0', '-5', 'abc', '1.250,50', '99999999999'] as $bad) {
            $this->json('POST', '/api/mobile/payments', $this->body(['amount' => $bad]), $t)->assertStatus(422);
        }
        $this->json('POST', '/api/mobile/payments', $this->body(['method' => 'bitcoin']), $t)->assertStatus(422);
        $this->json('POST', '/api/mobile/payments', $this->body(['client_uuid' => 'abc']), $t)->assertStatus(422);
        $this->json('POST', '/api/mobile/payments', $this->body(), null)->assertStatus(401);
        $this->assertSame(0, $this->rows('payments'));
        // Başka satışçının uuid'ini tahmin edip kaydını göremez
        $b = $this->body();
        $this->json('POST', '/api/mobile/payments', $b, $t)->assertStatus(201);
        $this->json('POST', '/api/mobile/payments', $b + ['account_id' => $this->other['id']], $this->token('mehmet@demirtas.test'))->assertForbidden();
    }
}
