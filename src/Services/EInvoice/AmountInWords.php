<?php

namespace App\Services\EInvoice;

/** 1234,56 -> "BinİkiYüzOtuzDörtTürkLirasıElliAltıKuruş" (faturalardaki "Yalnız ..." satırı) */
final class AmountInWords
{
    private const ONES = ['', 'Bir', 'İki', 'Üç', 'Dört', 'Beş', 'Altı', 'Yedi', 'Sekiz', 'Dokuz'];
    private const TENS = ['', 'On', 'Yirmi', 'Otuz', 'Kırk', 'Elli', 'Altmış', 'Yetmiş', 'Seksen', 'Doksan'];
    private const GROUPS = ['', 'Bin', 'Milyon', 'Milyar', 'Trilyon'];

    public static function tl(int $kurus): string
    {
        $lira = intdiv($kurus, 100);
        $k = $kurus % 100;
        $s = ($lira === 0 ? 'Sıfır' : self::words($lira)) . 'TürkLirası';
        if ($k > 0) $s .= self::words($k) . 'Kuruş';
        return $s;
    }

    public static function words(int $n): string
    {
        if ($n === 0) return '';
        $out = '';
        $g = 0;
        while ($n > 0) {
            $chunk = $n % 1000;
            if ($chunk) {
                $w = self::hundreds($chunk);
                // Türkçede "BirBin" değil "Bin" denir
                if ($g === 1 && $chunk === 1) $w = '';
                $out = $w . self::GROUPS[$g] . $out;
            }
            $n = intdiv($n, 1000);
            $g++;
        }
        return $out;
    }

    private static function hundreds(int $n): string
    {
        $h = intdiv($n, 100);
        $rest = $n % 100;
        $s = $h ? ($h === 1 ? '' : self::ONES[$h]) . 'Yüz' : '';
        return $s . self::TENS[intdiv($rest, 10)] . self::ONES[$rest % 10];
    }
}
