<?php

namespace App\Support;

use App\Domain\Support\Quantity;

/** Görünüm biçimlendirme: kuruş -> "1.234,56", milli -> "12,5" */
final class Fmt
{
    public static function tl(?int $kurus, bool $symbol = false): string
    {
        if ($kurus === null) return '—';
        return number_format($kurus / 100, 2, ',', '.') . ($symbol ? ' ₺' : '');
    }

    public static function qty(?int $milli): string
    {
        if ($milli === null) return '—';
        $s = Quantity::fromMilli($milli);
        [$int, $frac] = array_pad(explode('.', ltrim($s, '-')), 2, '');
        return (str_starts_with($s, '-') ? '-' : '') . number_format((int) $int, 0, ',', '.') . ($frac !== '' ? ',' . $frac : '');
    }

    public static function date($d): string
    {
        return $d ? date('d.m.Y', strtotime((string) $d)) : '—';
    }

    public static function datetime($d): string
    {
        return $d ? date('d.m.Y H:i', strtotime((string) $d)) : '—';
    }

    /** Bakiye: + borçlu (B), − alacaklı (A) */
    public static function balance(int $kurus): string
    {
        return self::tl(abs($kurus)) . ' ' . ($kurus > 0 ? '(B)' : ($kurus < 0 ? '(A)' : ''));
    }
}
