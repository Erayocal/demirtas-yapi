<?php

namespace App\Services;

use App\Core\Db;

/**
 * Yıllık artan belge numaraları. Satır kilidi (SELECT ... FOR UPDATE) ile artırılır:
 * aynı anda kesilen iki fatura aynı numarayı alamaz. Çağıran kod bir transaction içinde olmalıdır.
 *
 *   fatura:   DMR2026000000001  (GİB: 3 harf + yıl + 9 hane = 16 karakter)
 *   sipariş:  SIP-2026-000001
 */
final class DocumentNumber
{
    public static function next(string $name, ?int $year = null): int
    {
        $year ??= (int) substr(Db::today(), 0, 4);
        Db::run('INSERT IGNORE INTO sequences (name, year, value) VALUES (?, ?, 0)', [$name, $year]);
        $value = (int) Db::value('SELECT value FROM sequences WHERE name = ? AND year = ? FOR UPDATE', [$name, $year]) + 1;
        Db::run('UPDATE sequences SET value = ? WHERE name = ? AND year = ?', [$value, $name, $year]);
        return $value;
    }

    public static function invoice(int $year): string
    {
        return sprintf('DMR%04d%09d', $year, self::next('invoice', $year));
    }

    public static function formatted(string $name, string $prefix, int $year): string
    {
        return sprintf('%s-%04d-%06d', $prefix, $year, self::next($name, $year));
    }
}
