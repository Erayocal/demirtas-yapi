<?php

namespace Tests\Feature;

use App\Core\Config;
use App\Core\Db;
use App\Core\Mailer;
use App\Core\Session;
use Tests\TestCase;

/** Parolamı unuttum (tek kullanımlık, süreli, özetlenmiş anahtar) ve ekstrenin e-postayla gönderimi. */
class MailFlowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Mailer::fake();
        Config::set('APP_URL', 'https://demirtas.example');
    }

    protected function tearDown(): void
    {
        Mailer::unfake();
        Config::set('APP_URL', null);
        parent::tearDown();
    }

    private function requestLink(string $email): ?string
    {
        Session::put('user_id', null);
        $this->http('POST', '/parolami-unuttum', ['email' => $email])->assertRedirect('/parolami-unuttum');
        $all = Mailer::sent();
        $mail = $all ? end($all) : null;
        if (!$mail) return null;
        preg_match('#https://demirtas\.example/parola-sifirla\?t=([0-9a-f]{64})#', $mail['html'], $m);
        return $m[1] ?? null;
    }

    public function test_parola_sifirlama_tam_akis(): void
    {
        $this->http('GET', '/login')->assertOk()->assertSee('Parolamı unuttum');
        $token = $this->requestLink('Emre@Demirtas.test');
        $this->assertNotNull($token, 'Bağlantı APP_URL ile kurulmalı');
        $this->assertSame('emre@demirtas.test', Mailer::sent()[0]['to']);
        // Veritabanında anahtarın kendisi değil özeti var
        $this->assertSame(0, $this->rows('password_resets', 'token_hash = ?', [$token]));
        $this->assertSame(1, $this->rows('password_resets', 'token_hash = ?', [hash('sha256', $token)]));
        $this->http('GET', '/parola-sifirla?t=' . $token)->assertOk()->assertSee('Yeni parola belirle')->assertSee($token);
        $this->http('POST', '/parola-sifirla', ['t' => $token, 'password' => 'kisa', 'password_confirmation' => 'kisa'])->assertSessionHasErrors('password');
        $this->http('POST', '/parola-sifirla', ['t' => $token, 'password' => 'YeniParola2026', 'password_confirmation' => 'YeniParola2026'])->assertRedirect('/login');
        $this->assertTrue(password_verify('YeniParola2026', Db::value("SELECT password FROM users WHERE email = 'emre@demirtas.test'")));
        $this->http('POST', '/login', ['email' => 'emre@demirtas.test', 'password' => 'YeniParola2026'])->assertRedirect('/baslangic');
        // Tek kullanımlık
        Session::put('user_id', null);
        $this->http('GET', '/parola-sifirla?t=' . $token)->assertOk()->assertSee('geçersiz');
        $this->http('POST', '/parola-sifirla', ['t' => $token, 'password' => 'BaskaParola2026', 'password_confirmation' => 'BaskaParola2026'])->assertRedirect('/parolami-unuttum');
        $this->assertSame(1, $this->rows('audit_logs', "event = 'password_reset'"));
    }

    public function test_kayitsiz_adres_ayni_yaniti_alir_e_posta_gitmez(): void
    {
        $this->requestLink('yok@demirtas.test');
        $this->assertSame('Bu adres kayıtlıysa parola sıfırlama bağlantısı gönderildi. Gelen kutunuzu (ve istenmeyen klasörünü) kontrol edin.', Session::flashed('ok'));
        $this->assertSame([], Mailer::sent());
        // Pasif kullanıcıya da gitmez
        Db::run("UPDATE users SET is_active = 0 WHERE email = 'mehmet@demirtas.test'");
        $this->requestLink('mehmet@demirtas.test');
        $this->assertSame([], Mailer::sent());
    }

    public function test_suresi_dolan_ve_yenisi_istenen_baglanti_gecersiz(): void
    {
        $first = $this->requestLink('emre@demirtas.test');
        $second = $this->requestLink('emre@demirtas.test');
        $this->assertNotSame($first, $second);
        $this->http('GET', '/parola-sifirla?t=' . $first)->assertSee('geçersiz');
        $this->http('GET', '/parola-sifirla?t=' . $second)->assertSee('Yeni parola belirle');
        Db::$testNow = date('Y-m-d H:i:s', strtotime('+61 minutes'));
        $this->http('GET', '/parola-sifirla?t=' . $second)->assertSee('geçersiz');
        $this->http('GET', '/parola-sifirla?t=abc')->assertSee('geçersiz');
    }

    public function test_sifirlama_mobil_oturumlari_kapatir(): void
    {
        $token = $this->json('POST', '/api/mobile/login', ['email' => 'emre@demirtas.test', 'password' => 'Demirtas!2026', 'device_name' => 't'])->json('token');
        $link = $this->requestLink('emre@demirtas.test');
        $this->http('POST', '/parola-sifirla', ['t' => $link, 'password' => 'YeniParola2026', 'password_confirmation' => 'YeniParola2026']);
        $this->json('GET', '/api/mobile/sync', [], $token)->assertStatus(401);
    }

    public function test_e_posta_ayari_yoksa_durust_mesaj(): void
    {
        Mailer::unfake();
        $this->http('GET', '/parolami-unuttum')->assertOk()->assertSee('yapılandırılmamış')->assertDontSee('Bağlantı gönder');
        $c = $this->customer(['code' => '120.01.995', 'email' => 'musteri@firma.com']);
        $this->http('GET', "/cariler/{$c['id']}", [], $this->user('muhasebe'))->assertOk()->assertDontSee('Ekstreyi e-postayla gönder');
        $this->http('POST', "/cariler/{$c['id']}/ekstre-gonder", [], $this->user('muhasebe'))->assertSessionHas('error');
    }

    public function test_ekstre_pdf_ekiyle_gonderilir(): void
    {
        $c = $this->customer(['code' => '120.01.996', 'email' => 'muhasebe@musteri.com']);
        $muh = $this->user('muhasebe');
        $this->http('GET', "/cariler/{$c['id']}", [], $muh)->assertOk()->assertSee('Ekstreyi e-postayla gönder');
        $this->http('POST', "/cariler/{$c['id']}/ekstre-gonder?from=2026-01-01&to=2026-06-30", [], $muh)->assertRedirect();
        $mail = Mailer::sent()[0];
        $this->assertSame('muhasebe@musteri.com', $mail['to']);
        $this->assertStringContainsString('01.01.2026 – 30.06.2026', $mail['html']);
        $this->assertStringStartsWith('%PDF', $mail['attachments'][0]['content']);
        $this->assertSame(1, $this->rows('audit_logs', "event = 'statement_sent'"));
        // Başka adrese, geçersiz adres, yetkisiz rol
        $this->http('POST', "/cariler/{$c['id']}/ekstre-gonder", ['email' => 'baska@firma.com'], $muh)->assertRedirect();
        $this->assertSame('baska@firma.com', Mailer::sent()[1]['to']);
        $this->http('POST', "/cariler/{$c['id']}/ekstre-gonder", ['email' => 'gecersiz'], $muh)->assertSessionHasErrors('email');
        $this->http('POST', "/cariler/{$c['id']}/ekstre-gonder", [], $this->user('depo'))->assertForbidden();
        $this->http('POST', "/cariler/{$c['id']}/ekstre-gonder?from=2026-12-31&to=2026-01-01", [], $muh)->assertNotFound();
    }
}
