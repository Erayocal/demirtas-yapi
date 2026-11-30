<?php

namespace App\Core;

/**
 * Ayarlar ortam değişkenlerinden okunur. Yerelde kök dizindeki .env dosyası da yüklenir
 * (gerçek ortam değişkeni varsa .env'deki değer onu ezmez). Gizli bilgiler (parola, API anahtarı)
 * hiçbir zaman koda yazılmaz.
 */
final class Config
{
    private static array $values = [];
    private static bool $loaded = false;

    public static function load(string $root): void
    {
        self::$loaded = true;
        $file = $root . '/.env';
        if (!is_file($file)) return;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) $v = substr($v, 1, -1);
            if (getenv($k) === false) self::$values[$k] = $v;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$values)) {
            $v = self::$values[$key];
        } else {
            $v = getenv($key);
            if ($v === false) return $default;
        }
        return $v === '' ? $default : $v;
    }

    public static function set(string $key, mixed $value): void
    {
        self::$values[$key] = $value;
    }

    public static function isProduction(): bool
    {
        return self::get('APP_ENV', 'production') === 'production';
    }
}
