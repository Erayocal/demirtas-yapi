<?php

namespace App\Core;

/**
 * PHP oturumu. Çerez: HttpOnly, SameSite=Lax, HTTPS'te Secure.
 * "Flash" değerleri yalnızca bir sonraki istekte görünür (başarı/hata mesajları, form hataları).
 */
final class Session
{
    private static array $fake = [];
    private static bool $useFake = false;

    public static function start(bool $secure): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        session_name('demirtas_oturum');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $secure]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', '28800');
        session_start();
        // Önceki istekten gelen flash değerleri bu istekte okunur, sonra silinir
        $_SESSION['_flash_now'] = $_SESSION['_flash_next'] ?? [];
        $_SESSION['_flash_next'] = [];
    }

    /** Testler için: gerçek oturum yerine bellek */
    public static function fake(): void
    {
        self::$useFake = true;
        self::$fake = ['_flash_now' => [], '_flash_next' => []];
    }

    private static function &store(): array
    {
        if (self::$useFake) return self::$fake;
        if (!isset($_SESSION)) $_SESSION = [];
        return $_SESSION;
    }

    public static function get(string $key, mixed $default = null): mixed { return self::store()[$key] ?? $default; }
    public static function put(string $key, mixed $value): void { $s = &self::store(); $s[$key] = $value; }
    public static function forget(string $key): void { $s = &self::store(); unset($s[$key]); }

    public static function flash(string $key, mixed $value): void { $s = &self::store(); $s['_flash_next'][$key] = $value; }

    public static function flashed(string $key, mixed $default = null): mixed
    {
        $s = &self::store();
        return $s['_flash_now'][$key] ?? $s['_flash_next'][$key] ?? $default;
    }

    /** Bu istekte okunmamış flash değerlerini (hata/başarı mesajı, form girdisi) bir sonraki isteğe aktarır: ara yönlendirmede kaybolmasın */
    public static function reflash(): void
    {
        $s = &self::store();
        $s['_flash_next'] = ($s['_flash_now'] ?? []) + ($s['_flash_next'] ?? []);
    }

    /** Test: flash değerlerini "sonraki istek"e taşı */
    public static function ageFlash(): void
    {
        $s = &self::store();
        $s['_flash_now'] = $s['_flash_next'] ?? [];
        $s['_flash_next'] = [];
    }

    public static function regenerate(): void
    {
        if (!self::$useFake && session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    }

    public static function destroy(): void
    {
        $s = &self::store();
        $s = ['_flash_now' => [], '_flash_next' => []];
        if (!self::$useFake && session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    }
}
