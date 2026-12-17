<?php

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Config;
use App\Core\Db;
use App\Core\Mailer;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

/**
 * "Parolamı unuttum".
 *  - Yanıt, e-posta kayıtlı olsun olmasın AYNIDIR (hangi adreslerin kullanıcı olduğu öğrenilemez).
 *  - Bağlantıdaki anahtar 32 bayt rastgeledir; veritabanında yalnızca SHA-256 özeti tutulur, 60 dakika geçerlidir, tek kullanımlıktır.
 *    Yeni istek eskilerini geçersiz kılar. Parola değişince kullanıcının mobil oturumları kapanır.
 *  - Bağlantı adresi APP_URL'den kurulur (istekteki Host başlığına güvenilmez: başkasının alan adına yönlendirme saldırısı).
 *  - E-posta ayarı yoksa ekran bunu açıkça söyler; parola patron tarafından Kullanıcılar ekranından yenilenir.
 */
final class PasswordResetController
{
    private const TTL_MINUTES = 60;

    public function requestForm(Request $r): Response
    {
        return View::page('auth/forgot', ['mailReady' => Mailer::configured(), 'layout' => null]);
    }

    public function sendLink(Request $r): Response
    {
        $d = Validator::validate($r->body, ['email' => 'required|email'], ['email' => 'E-posta']);
        if (!Mailer::configured()) return Response::redirect(route('password.request'));
        $user = Db::one('SELECT * FROM users WHERE email = ? AND is_active = 1', [mb_strtolower(trim($d['email']))]);
        if ($user) {
            $token = bin2hex(random_bytes(32));
            Db::run('UPDATE password_resets SET used_at = ? WHERE user_id = ? AND used_at IS NULL', [Db::now(), (int) $user['id']]);
            Db::insert('password_resets', ['user_id' => (int) $user['id'], 'token_hash' => hash('sha256', $token),
                'expires_at' => date('Y-m-d H:i:s', strtotime(Db::now() . ' +' . self::TTL_MINUTES . ' minutes')), 'created_at' => Db::now()]);
            $base = rtrim((string) Config::get('APP_URL', ''), '/');
            if ($base === '' && !Config::isProduction()) $base = LandingController::baseUrl($r);
            $link = $base . '/parola-sifirla?t=' . $token;
            try {
                Mailer::send($user['email'], 'Parola sıfırlama · Demirtaş Yapı Market', '<p>Merhaba ' . e($user['name']) . ',</p>'
                    . '<p>Parolanızı sıfırlamak için aşağıdaki bağlantıya tıklayın. Bağlantı ' . self::TTL_MINUTES . ' dakika geçerlidir ve bir kez kullanılabilir.</p>'
                    . '<p><a href="' . e($link) . '">' . e($link) . '</a></p><p>Bu isteği siz yapmadıysanız bu e-postayı dikkate almayın; parolanız değişmez.</p>');
                Audit::record('password_reset_requested', 'users', (int) $user['id']);
            } catch (\RuntimeException $e) {
                error_log('Parola sıfırlama e-postası: ' . $e->getMessage());
            }
        }
        return Response::redirect(route('password.request'))->with('ok', 'Bu adres kayıtlıysa parola sıfırlama bağlantısı gönderildi. Gelen kutunuzu (ve istenmeyen klasörünü) kontrol edin.');
    }

    public function resetForm(Request $r): Response
    {
        $row = $this->valid((string) $r->input('t', ''));
        return View::page('auth/reset', ['token' => $row ? (string) $r->input('t') : null, 'layout' => null]);
    }

    public function reset(Request $r): Response
    {
        $d = Validator::validate($r->body, ['t' => 'required|string|max:100', 'password' => 'required|string|max:200', 'password_confirmation' => 'required|string'],
            ['password' => 'Yeni parola', 'password_confirmation' => 'Yeni parola (tekrar)']);
        return Db::transaction(function () use ($d) {
            $row = $this->valid($d['t'], true);
            if (!$row) return Response::redirect(route('password.request'))->with('error', 'Bağlantı geçersiz veya süresi dolmuş. Yeniden isteyin.');
            if ($d['password'] !== $d['password_confirmation']) throw new ValidationException(['password_confirmation' => 'Yeni parolalar eşleşmiyor.']);
            UserController::assertStrong($d['password']);
            Db::update('users', (int) $row['user_id'], ['password' => password_hash($d['password'], PASSWORD_BCRYPT)]);
            Db::run('UPDATE password_resets SET used_at = ? WHERE id = ?', [Db::now(), (int) $row['id']]);
            Db::run('DELETE FROM api_tokens WHERE user_id = ?', [(int) $row['user_id']]);
            Audit::record('password_reset', 'users', (int) $row['user_id']);
            return Response::redirect('/login')->with('ok', 'Parolanız değiştirildi, yeni parolanızla giriş yapın.');
        });
    }

    private function valid(string $token, bool $lock = false): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
        return Db::one('SELECT r.* FROM password_resets r JOIN users u ON u.id = r.user_id AND u.is_active = 1
            WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > ?' . ($lock ? ' FOR UPDATE' : ''), [hash('sha256', $token), Db::now()]);
    }
}
