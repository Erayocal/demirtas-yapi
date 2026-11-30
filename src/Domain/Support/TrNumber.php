<?php

namespace App\Domain\Support;

/**
 * Excel'den gelen "kirli" sayıları çözer. Sonuç: [değer|null, notlar[]]
 *
 * Desteklenen örnekler (hepsi eski kayıtlarda gerçekten var):
 *   16.650,41  115101.47  ₺49.745,87  224.164,61 TL  50.000  75.000 TL  25 bin
 *   12,500,00 (hatalı ayraç)  -18.390,45  4.500 (ödeme sözü var)  0,20  %20
 */
final class TrNumber
{
    /** @return array{0: ?string, 1: string[]}  değer ondalık string ("1234.56") */
    public static function parse(mixed $raw): array
    {
        $notes = [];
        if ($raw === null) return [null, []];
        if (is_int($raw) || is_float($raw)) {
            return [self::fmt((float) $raw), []];
        }
        $s = trim((string) $raw);
        if ($s === '' || $s === '-' || $s === '?') return [null, $s === '?' ? ['belirsiz değer "?"'] : []];

        $lower = mb_strtolower($s);
        if (str_contains($lower, 'yaklaşık') || str_contains($lower, 'civarı')) {
            return [null, ["yaklaşık değer kabul edilmedi: \"$s\""]];
        }

        // Parantez içi açıklamaları ayır: "4.500 (ödeme sözü var)"
        if (preg_match('/\(([^)]*)\)/u', $s, $m)) {
            $notes[] = 'açıklama ayrıldı: "' . trim($m[1]) . '"';
            $s = trim(preg_replace('/\([^)]*\)/u', '', $s));
        }

        $multiplier = 1;
        if (preg_match('/\bbin\b/iu', $s)) {
            $multiplier = 1000;
            $s = preg_replace('/\bbin\b/iu', '', $s);
            $notes[] = '"bin" ifadesi sayıya çevrildi';
        }

        $s = str_replace(['₺', 'TL', 'tl', 'TRY', '€', 'EUR', ' ', "\u{00A0}"], '', $s);
        $neg = str_starts_with($s, '-');
        $s = ltrim($s, '-+');

        if (!preg_match('/^[\d.,]+$/', $s)) {
            return [null, ["sayıya çevrilemedi: \"$raw\""]];
        }

        $dots = substr_count($s, '.');
        $commas = substr_count($s, ',');

        if ($dots > 0 && $commas > 0) {
            // Son görülen ayraç ondalık ayracıdır
            if (strrpos($s, ',') > strrpos($s, '.')) {
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif ($commas > 1) {
            // "12,500,00": son virgül ondalık (2 hane) ise öncekiler binlik
            $last = strrpos($s, ',');
            if (strlen($s) - $last - 1 === 2) {
                $s = str_replace(',', '', substr($s, 0, $last)) . '.' . substr($s, $last + 1);
                $notes[] = "hatalı ayraç düzeltildi: \"$raw\"";
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif ($commas === 1) {
            $s = str_replace(',', '.', $s);
        } elseif ($dots > 1) {
            $s = str_replace('.', '', $s);           // 1.234.567
        } elseif ($dots === 1) {
            $after = strlen($s) - strpos($s, '.') - 1;
            if ($after === 3) {
                $s = str_replace('.', '', $s);       // 50.000 -> binlik ayraç
            }                                        // 115101.47 -> ondalık
        }

        if (!is_numeric($s)) return [null, ["sayıya çevrilemedi: \"$raw\""]];
        $v = (float) $s * $multiplier;
        return [self::fmt($neg ? -$v : $v), $notes];
    }

    private static function fmt(float $v): string
    {
        return number_format(round($v, 4), 4, '.', '') === '-0.0000' ? '0.0000' : number_format(round($v, 4), 4, '.', '');
    }
}
