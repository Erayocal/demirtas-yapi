<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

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
        $year ??= (int) now()->format('Y');
        DB::table('sequences')->insertOrIgnore(['name' => $name, 'year' => $year, 'value' => 0]);
        $row = DB::table('sequences')->where(['name' => $name, 'year' => $year])->lockForUpdate()->first();
        $value = $row->value + 1;
        DB::table('sequences')->where(['name' => $name, 'year' => $year])->update(['value' => $value]);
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
