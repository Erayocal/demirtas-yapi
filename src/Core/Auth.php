<?php

namespace App\Core;

use App\Support\Permissions;

/**
 * Kimlik ve yetki. Web: oturum; mobil API: Bearer token (api_tokens tablosunda SHA-256 özeti saklanır,
 * token'ın kendisi veritabanında yoktur). Yetki kararı her zaman Permissions::MAP'ten verilir.
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $resolved = false;

    public static function user(): ?array
    {
        if (!self::$resolved) {
            self::$resolved = true;
            $id = Session::get('user_id');
            if ($id) {
                $u = Db::one('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int) $id]);
                self::$user = $u;
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return isset(self::user()['id']) ? (int) self::user()['id'] : null;
    }

    public static function role(): ?string { return self::user()['role'] ?? null; }

    public static function setUser(?array $user): void
    {
        self::$user = $user;
        self::$resolved = true;
    }

    public static function attempt(string $email, string $password): ?array
    {
        $u = Db::one('SELECT * FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        // Kullanıcı yoksa da hash doğrulaması yapılır: yanıt süresinden e-postanın var olup olmadığı anlaşılmasın
        static $dummy = null;
        $dummy ??= password_hash('yok', PASSWORD_BCRYPT);
        $ok = password_verify($password, $u['password'] ?? $dummy);
        return ($u && $ok && $u['is_active']) ? $u : null;
    }

    public static function login(array $user): void
    {
        Session::regenerate();             // oturum sabitleme (session fixation) saldırısına karşı
        Session::put('user_id', (int) $user['id']);
        self::setUser($user);
    }

    public static function logout(): void
    {
        Session::destroy();
        self::setUser(null);
    }

    public static function can(string $ability): bool
    {
        return Permissions::allows(self::role(), $ability);
    }

    public static function authorize(string $ability): void
    {
        if (!self::can($ability)) throw new HttpException(403);
    }

    // ---- Mobil API token'ları ----

    public static function issueToken(int $userId, string $name): string
    {
        $plain = bin2hex(random_bytes(32));
        $id = Db::insert('api_tokens', ['user_id' => $userId, 'name' => mb_substr($name, 0, 100),
            'token' => hash('sha256', $plain), 'created_at' => Db::now()]);
        return $id . '|' . $plain;
    }

    public static function userFromToken(?string $token): ?array
    {
        if (!$token || !str_contains($token, '|')) return null;
        [$id, $plain] = explode('|', $token, 2);
        $row = Db::one('SELECT * FROM api_tokens WHERE id = ?', [(int) $id]);
        if (!$row || !hash_equals($row['token'], hash('sha256', $plain))) return null;
        Db::run('UPDATE api_tokens SET last_used_at = ? WHERE id = ?', [Db::now(), (int) $id]);
        $u = Db::one('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int) $row['user_id']]);
        if ($u) $u['_token_id'] = (int) $id;
        return $u;
    }

    public static function revokeToken(int $tokenId): void
    {
        Db::run('DELETE FROM api_tokens WHERE id = ?', [$tokenId]);
    }
}
