<?php

namespace App\Domain\Support;

/**
 * Miktarlar binde bir hassasiyetle (milli-birim) tam sayı olarak tutulur.
 * 12,5 kg -> 12500, 1 torba -> 1000. Böylece kg ve ton dönüşümlerinde kayıp olmaz.
 */
final class Quantity
{
    public const SCALE = 1000;

    public static function toMilli(string|int|float $q): int
    {
        if (is_int($q)) {
            return $q * self::SCALE;
        }
        $s = str_replace(',', '.', trim((string) $q));
        if (!preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            throw new \InvalidArgumentException("Geçersiz miktar: $q");
        }
        $neg = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '0');
        $frac = str_pad($frac, 4, '0');
        $m = (int) $int * self::SCALE + (int) substr($frac, 0, 3) + ((int) $frac[3] >= 5 ? 1 : 0);
        return $neg ? -$m : $m;
    }

    public static function fromMilli(int $m): string
    {
        $neg = $m < 0;
        $m = abs($m);
        $frac = rtrim(str_pad((string) ($m % self::SCALE), 3, '0', STR_PAD_LEFT), '0');
        return ($neg ? '-' : '') . intdiv($m, self::SCALE) . ($frac !== '' ? '.' . $frac : '');
    }
}
