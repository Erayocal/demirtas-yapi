<?php

namespace App\Domain\Support;

/** Türkçe büyük/küçük harf ve eşleştirme anahtarı yardımcıları (I/ı, İ/i sorunu). */
final class TrText
{
    public static function lower(string $s): string
    {
        return mb_strtolower(strtr($s, ['I' => 'ı', 'İ' => 'i']), 'UTF-8');
    }

    public static function upper(string $s): string
    {
        return mb_strtoupper(strtr($s, ['i' => 'İ', 'ı' => 'I']), 'UTF-8');
    }

    /** "sıvas" / "SIVAS" / "Sıvas" -> "Sivas" (bilinen il adlarına eşler) */
    public static function title(string $s): string
    {
        $words = preg_split('/\s+/u', trim(self::lower($s)));
        return implode(' ', array_map(fn ($w) => self::upper(mb_substr($w, 0, 1)) . mb_substr($w, 1), $words));
    }

    public static function squish(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * Eşleştirme anahtarı: aksan/büyük harf/şirket türü eklerinden bağımsız.
     * "ÇELIK TESISAT LTD STI" ve "Çelik Tesisat Tic. Ltd. Şti." -> "celik tesisat"
     */
    public static function matchKey(string $s): string
    {
        $s = self::lower($s);
        $s = preg_replace('/\(.*?\)/u', ' ', $s);
        $s = strtr($s, ['ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'ö' => 'o', 'ş' => 's', 'ü' => 'u', 'i̇' => 'i', "\u{0307}" => '']);
        $s = preg_replace('/[^a-z0-9 ]/', ' ', $s);
        $stop = ['san', 've', 'tic', 'ltd', 'sti', 'as', 'a', 's', 'ltdsti', 'sanayi', 'ticaret', 'limited', 'sirketi', 'eski', 'kayit'];
        $words = array_filter(explode(' ', $s), fn ($w) => $w !== '' && !in_array($w, $stop, true));
        return implode(' ', $words);
    }
}
