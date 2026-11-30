<?php

namespace App\Core;

/**
 * Basit sabit pencere sayacı (veritabanında). Giriş denemeleri, demo formu, asistan ve mobil API için.
 */
final class RateLimiter
{
    /** @return bool false = sınır aşıldı */
    public static function hit(string $key, int $max, int $decaySeconds): bool
    {
        $key = substr(hash('sha256', $key), 0, 64);
        $now = time();
        return Db::transaction(function () use ($key, $max, $decaySeconds, $now) {
            $row = Db::one('SELECT hits, reset_at FROM rate_limits WHERE `key` = ? FOR UPDATE', [$key]);
            if (!$row || (int) $row['reset_at'] <= $now) {
                Db::run('REPLACE INTO rate_limits (`key`, hits, reset_at) VALUES (?, 1, ?)', [$key, $now + $decaySeconds]);
                return true;
            }
            if ((int) $row['hits'] >= $max) return false;
            Db::run('UPDATE rate_limits SET hits = hits + 1 WHERE `key` = ?', [$key]);
            return true;
        });
    }
}
