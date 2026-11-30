<?php

namespace App\Domain\Support;

/**
 * Eski kayıtlardaki 13 farklı tarih biçimini çözer. Türkiye'de gün önce yazılır;
 * "5/9/24" gibi gün/ay ayırt edilemeyen değerler GG/AA kabul edilir ve uyarı üretir.
 */
final class TrDate
{
    /** @return array{0: ?string, 1: string[]}  Y-m-d */
    public static function parse(mixed $raw): array
    {
        if ($raw === null || $raw === '') return [null, []];
        if ($raw instanceof \DateTimeInterface) return [$raw->format('Y-m-d'), []];
        if (is_int($raw) || is_float($raw)) {
            // Excel seri tarihi (1900 sistemi)
            $d = (new \DateTimeImmutable('1899-12-30'))->modify('+' . (int) $raw . ' days');
            return [$d->format('Y-m-d'), []];
        }
        $s = trim((string) $raw);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)) {
            return self::build((int) $m[1], (int) $m[2], (int) $m[3], $raw, []);
        }
        if (preg_match('#^(\d{1,2})[./-](\d{1,2})[./-](\d{2}|\d{4})$#', $s, $m)) {
            $y = (int) $m[3];
            if ($y < 100) $y += 2000;
            $notes = [];
            if ((int) $m[1] <= 12 && (int) $m[2] <= 12 && $m[1] !== $m[2] && str_contains($s, '/')) {
                $notes[] = "gün/ay belirsiz, GG/AA kabul edildi: \"$s\"";
            }
            return self::build($y, (int) $m[2], (int) $m[1], $raw, $notes);
        }
        return [null, ["tarih çözülemedi: \"$s\""]];
    }

    private static function build(int $y, int $m, int $d, mixed $raw, array $notes): array
    {
        if (!checkdate($m, $d, $y)) return [null, ["geçersiz tarih: \"$raw\""]];
        return [sprintf('%04d-%02d-%02d', $y, $m, $d), $notes];
    }
}
