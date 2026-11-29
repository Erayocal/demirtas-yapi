<?php

namespace App\Domain\Support;

/**
 * VKN (10 hane, tüzel kişi) ve TCKN (11 hane, şahıs firması) doğrulama.
 * e-Fatura'da alıcı kimliği bu alandan gider; geçersiz numara faturayı reddettirir.
 */
final class TaxId
{
    public static function isValidVkn(string $v): bool
    {
        if (!preg_match('/^\d{10}$/', $v)) return false;
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $t = ((int) $v[$i] + (9 - $i)) % 10;
            if ($t === 0) continue;
            $r = ($t * (2 ** (9 - $i))) % 9;
            $sum += $r === 0 ? 9 : $r;
        }
        return (10 - $sum % 10) % 10 === (int) $v[9];
    }

    public static function isValidTckn(string $v): bool
    {
        if (!preg_match('/^[1-9]\d{10}$/', $v)) return false;
        $d = array_map('intval', str_split($v));
        $odd = $d[0] + $d[2] + $d[4] + $d[6] + $d[8];
        $even = $d[1] + $d[3] + $d[5] + $d[7];
        if ((($odd * 7 - $even) % 10 + 10) % 10 !== $d[9]) return false;
        return array_sum(array_slice($d, 0, 10)) % 10 === $d[10];
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: string[]}  [numara, tip VKN|TCKN|null, notlar]
     * Excel sayı olarak saklanan VKN'lerin baştaki sıfırlarını siler (0045614943 -> 45614943).
     * Hücre SAYI tipindeyse ve sıfır eklenince geçerli oluyorsa düzeltilir.
     */
    public static function normalize(mixed $raw): array
    {
        if ($raw === null || trim((string) $raw) === '') return [null, null, ['VKN/TCKN boş']];
        $wasNumeric = is_int($raw) || is_float($raw);
        $v = preg_replace('/\D/', '', (string) (is_float($raw) ? (int) $raw : $raw));

        if (strlen($v) === 10 && self::isValidVkn($v)) return [$v, 'VKN', []];
        if (strlen($v) === 11 && self::isValidTckn($v)) return [$v, 'TCKN', []];

        if (strlen($v) < 10 && $wasNumeric) {
            $padded = str_pad($v, 10, '0', STR_PAD_LEFT);
            if (self::isValidVkn($padded)) {
                return [$padded, 'VKN', ["Excel'in sildiği baştaki sıfır geri eklendi: $v -> $padded"]];
            }
        }
        $type = strlen($v) === 11 ? 'TCKN' : (strlen($v) === 10 ? 'VKN' : null);
        return [$v, $type, ["geçersiz " . ($type ?? 'VKN/TCKN') . " ($v, " . strlen($v) . " hane) — kontrol haneleri tutmuyor, e-Fatura öncesi düzeltilmeli"]];
    }
}
