<?php

namespace App\Domain\Support;

/**
 * Para hesapları KURUŞ cinsinden tam sayı (int) olarak yapılır.
 * float ile para hesabı yuvarlama hatası üretir (0.1 + 0.2 != 0.3), bu yüzden kullanılmaz.
 */
final class Money
{
    /** "1234.56" | 1234.56 | "1234,56" -> 123456 kuruş */
    public static function toKurus(string|int|float $tl): int
    {
        if (is_int($tl)) {
            return $tl * 100;
        }
        $s = str_replace(',', '.', trim((string) $tl));
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            throw new \InvalidArgumentException("Geçersiz tutar: $tl");
        }
        $neg = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '0');
        $frac = str_pad($frac, 3, '0');
        // 3. haneye bakarak yarım-yukarı yuvarla
        $k = (int) $int * 100 + (int) substr($frac, 0, 2) + ((int) $frac[2] >= 5 ? 1 : 0);
        return $neg ? -$k : $k;
    }

    public static function toTl(int $kurus): string
    {
        $neg = $kurus < 0;
        $k = abs($kurus);
        return ($neg ? '-' : '') . intdiv($k, 100) . '.' . str_pad((string) ($k % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function format(int $kurus): string
    {
        return number_format($kurus / 100, 2, ',', '.');
    }

    /** a / b, yarım-yukarı (half-up, ticari yuvarlama), negatif sayılar için simetrik. */
    public static function divRound(int $a, int $b): int
    {
        if ($b <= 0) {
            throw new \InvalidArgumentException('Bölen pozitif olmalı');
        }
        $sign = $a < 0 ? -1 : 1;
        $a = abs($a);
        return $sign * intdiv(2 * $a + $b, 2 * $b);
    }
}
