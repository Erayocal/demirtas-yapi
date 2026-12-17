<?php

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Support\Permissions;

/**
 * Kullanıcı yönetimi (yalnızca patron) ve herkesin kendi parolasını değiştirmesi.
 * Kurallar: parola en az 10 karakter, harf + rakam; kullanıcı silinmez (geçmiş kayıtlar ona bağlı), pasif yapılır;
 * son aktif patron pasif yapılamaz / rolü değiştirilemez (sistem kilitlenmesin); pasif kullanıcının
 * oturumu ve mobil token'ları hemen geçersiz olur.
 */
final class UserController
{
    public function index(Request $r): Response
    {
        return View::page('users/index', ['users' => Db::all('SELECT u.*, (SELECT COUNT(*) FROM accounts a WHERE a.salesperson_id = u.id) AS account_count
            FROM users u ORDER BY u.is_active DESC, u.role, u.name')]);
    }

    public function create(Request $r): Response
    {
        return View::page('users/form', ['u' => ['role' => 'satisci', 'is_active' => 1]]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validated($r, null);
        $id = Db::insert('users', ['name' => $d['name'], 'email' => $d['email'], 'role' => $d['role'], 'is_active' => 1,
            'password' => password_hash($d['password'], PASSWORD_BCRYPT)]);
        return Response::redirect(route('users.index'))->with('ok', "Kullanıcı oluşturuldu: {$d['email']}");
    }

    public function edit(Request $r): Response
    {
        $u = Db::find('users', (int) $r->param('id')) ?? throw new HttpException(404);
        return View::page('users/form', ['u' => $u]);
    }

    public function update(Request $r): Response
    {
        $u = Db::find('users', (int) $r->param('id')) ?? throw new HttpException(404);
        $d = $this->validated($r, $u);
        $active = (bool) $r->input('is_active');
        $lastPatron = $u['role'] === 'patron' && $u['is_active']
            && Db::int("SELECT COUNT(*) FROM users WHERE role = 'patron' AND is_active = 1") === 1;
        if ($lastPatron && (!$active || $d['role'] !== 'patron')) {
            throw new ValidationException(['role' => 'Son aktif patron pasif yapılamaz veya rolü değiştirilemez.']);
        }
        if ($d['role'] !== 'satisci' && $u['role'] === 'satisci' && Db::value('SELECT id FROM accounts WHERE salesperson_id = ? LIMIT 1', [(int) $u['id']])) {
            throw new ValidationException(['role' => 'Bu satışçıya atanmış cariler var; önce carileri başka satışçıya aktarın.']);
        }
        $data = ['name' => $d['name'], 'email' => $d['email'], 'role' => $d['role'], 'is_active' => (int) $active];
        if ($d['password'] !== '') $data['password'] = password_hash($d['password'], PASSWORD_BCRYPT);
        Db::update('users', (int) $u['id'], $data);
        if (!$active || $d['password'] !== '' || $d['role'] !== $u['role']) {
            Db::run('DELETE FROM api_tokens WHERE user_id = ?', [(int) $u['id']]);   // mobil oturumları kapat
        }
        if ($d['password'] !== '') Audit::record('password_reset', 'users', (int) $u['id']);
        return Response::redirect(route('users.index'))->with('ok', 'Kullanıcı güncellendi.');
    }

    public function passwordForm(Request $r): Response
    {
        return View::page('users/password');
    }

    public function changePassword(Request $r): Response
    {
        $d = Validator::validate($r->body, ['current' => 'required|string', 'password' => 'required|string', 'password_confirmation' => 'required|string'],
            ['current' => 'Mevcut parola', 'password' => 'Yeni parola', 'password_confirmation' => 'Yeni parola (tekrar)']);
        $user = Db::find('users', (int) Auth::id());
        if (!password_verify($d['current'], $user['password'])) throw new ValidationException(['current' => 'Mevcut parola hatalı.']);
        if ($d['password'] !== $d['password_confirmation']) throw new ValidationException(['password_confirmation' => 'Yeni parolalar eşleşmiyor.']);
        self::assertStrong($d['password']);
        Db::update('users', (int) $user['id'], ['password' => password_hash($d['password'], PASSWORD_BCRYPT)]);
        Db::run('DELETE FROM api_tokens WHERE user_id = ?', [(int) $user['id']]);
        Audit::record('password_changed', 'users', (int) $user['id']);
        return Response::redirect(route('home'))->with('ok', 'Parolanız değiştirildi.');
    }

    public function backupPage(Request $r): Response
    {
        return View::page('users/backup', ['last' => Db::one("SELECT a.created_at, u.name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
            WHERE a.event = 'backup_downloaded' ORDER BY a.id DESC LIMIT 1")]);
    }

    /** Tam veri yedeği (SQL, gzip). Yalnızca patron, parola teyidiyle; her indirme işlem kaydına yazılır. */
    public function backup(Request $r): Response
    {
        $user = Db::find('users', (int) Auth::id());
        if (!password_verify((string) $r->input('password', ''), $user['password'])) throw new ValidationException(['password' => 'Parola hatalı.']);
        $sql = (new \App\Services\BackupService())->toString();
        Audit::record('backup_downloaded', 'system', null, null, ['boyut_kb' => (int) round(strlen($sql) / 1024)]);
        return Response::download((string) gzencode($sql, 6), 'demirtas-yedek-' . date('Y-m-d-Hi') . '.sql.gz', 'application/gzip');
    }

    public static function assertStrong(string $pw): void
    {
        if (mb_strlen($pw) < 10 || !preg_match('/\pL/u', $pw) || !preg_match('/\d/', $pw)) {
            throw new ValidationException(['password' => 'Parola en az 10 karakter olmalı ve harf ile rakam içermeli.']);
        }
    }

    private function validated(Request $r, ?array $old): array
    {
        $d = Validator::validate($r->body, ['name' => 'required|string|max:255', 'email' => 'required|email',
            'role' => 'required|in:' . implode(',', array_keys(Permissions::ROLES)), 'password' => 'nullable|string|max:200'],
            ['name' => 'Ad soyad', 'email' => 'E-posta', 'role' => 'Rol', 'password' => 'Parola']);
        $d['email'] = mb_strtolower(trim($d['email']));
        if (Db::value('SELECT id FROM users WHERE email = ? AND id <> ?', [$d['email'], (int) ($old['id'] ?? 0)])) {
            throw new ValidationException(['email' => 'Bu e-posta başka kullanıcıda.']);
        }
        $d['password'] = (string) ($d['password'] ?? '');
        if ($old === null && $d['password'] === '') throw new ValidationException(['password' => 'Yeni kullanıcı için parola zorunlu.']);
        if ($d['password'] !== '') self::assertStrong($d['password']);
        return $d;
    }
}
