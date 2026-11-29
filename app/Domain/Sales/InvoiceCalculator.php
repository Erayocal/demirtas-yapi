<?php

namespace App\Domain\Sales;

use App\Domain\Support\Money;
use App\Domain\Support\Quantity;

/**
 * Fatura / sipariş tutar hesabı.
 *
 * Sıra (Türkiye ticari uygulaması ve UBL-TR ile uyumlu):
 *   1) Satır brüt      = miktar × birim fiyat (KDV hariç)
 *   2) Satır iskontosu = brüt × satır iskonto %
 *   3) Satır net       = brüt − satır iskontosu
 *   4) Genel (fatura altı) iskonto, satır netlerine ORANSAL dağıtılır
 *      (en büyük kalan yöntemi: dağıtılan kuruşların toplamı iskontoya birebir eşit olur)
 *   5) KDV matrahı     = satır net − payına düşen genel iskonto
 *   6) KDV             = matrah × KDV oranı (satır bazında yuvarlanır, oran bazında toplanır)
 *
 * Genel iskonto KDV'den ÖNCE uygulanır; aksi halde KDV fazla hesaplanır.
 * Tüm ara değerler kuruş (int) olarak tutulur.
 */
final class InvoiceCalculator
{
    public const ALLOWED_VAT = [0, 1, 10, 20];

    /**
     * @param array<int, array{qty: string|int|float, unit_price: string|int|float, discount_pct?: string|int|float, vat_rate: int}> $lines
     * @param array{type: 'pct'|'amount', value: string|int|float}|null $generalDiscount
     */
    public function calculate(array $lines, ?array $generalDiscount = null): InvoiceTotals
    {
        if ($lines === []) {
            throw new \InvalidArgumentException('Fatura en az bir satır içermeli');
        }

        $calc = [];
        foreach ($lines as $i => $l) {
            $qty = Quantity::toMilli($l['qty']);
            $price = Money::toKurus($l['unit_price']);
            $pctBp = self::pctToBasisPoints($l['discount_pct'] ?? 0);
            $vat = (int) $l['vat_rate'];

            if ($qty <= 0) throw new \InvalidArgumentException("Satır $i: miktar pozitif olmalı");
            if ($price < 0) throw new \InvalidArgumentException("Satır $i: fiyat negatif olamaz");
            if ($pctBp < 0 || $pctBp > 10000) throw new \InvalidArgumentException("Satır $i: iskonto %0-100 arası olmalı");
            if (!in_array($vat, self::ALLOWED_VAT, true)) throw new \InvalidArgumentException("Satır $i: geçersiz KDV oranı %$vat");

            $gross = Money::divRound($qty * $price, Quantity::SCALE);
            $lineDisc = Money::divRound($gross * $pctBp, 10000);
            $calc[$i] = ['gross' => $gross, 'line_discount' => $lineDisc, 'net' => $gross - $lineDisc, 'vat_rate' => $vat];
        }

        $sumNet = array_sum(array_column($calc, 'net'));
        $general = 0;
        if ($generalDiscount !== null && (float) $generalDiscount['value'] != 0) {
            $general = match ($generalDiscount['type']) {
                'pct' => Money::divRound($sumNet * self::pctToBasisPoints($generalDiscount['value']), 10000),
                'amount' => Money::toKurus($generalDiscount['value']),
                default => throw new \InvalidArgumentException('Genel iskonto tipi pct veya amount olmalı'),
            };
            if ($general < 0 || $general > $sumNet) {
                throw new \InvalidArgumentException('Genel iskonto 0 ile satır net toplamı arasında olmalı');
            }
        }

        $alloc = self::allocate($general, array_column($calc, 'net', null));
        $lineResults = [];
        $byRate = [];
        $i = 0;
        foreach ($calc as $key => $c) {
            $share = $alloc[$i++];
            $base = $c['net'] - $share;
            $vatAmt = Money::divRound($base * $c['vat_rate'], 100);
            $lineResults[$key] = new InvoiceLineTotals($c['gross'], $c['line_discount'], $share, $base, $c['vat_rate'], $vatAmt);
            $byRate[$c['vat_rate']] ??= ['base' => 0, 'vat' => 0];
            $byRate[$c['vat_rate']]['base'] += $base;
            $byRate[$c['vat_rate']]['vat'] += $vatAmt;
        }
        ksort($byRate);

        return new InvoiceTotals($lineResults, $byRate, $general);
    }

    /** "%12,5" | 12.5 -> 1250 baz puan */
    public static function pctToBasisPoints(string|int|float $pct): int
    {
        $s = str_replace([',', '%', ' '], ['.', '', ''], (string) $pct);
        return Money::divRound((int) round((float) $s * 10000), 100);
    }

    /**
     * $total kuruşu $weights oranında dağıtır; toplam her zaman tam $total olur.
     * En büyük kalan (Hamilton) yöntemi. Eşitlikte önce gelen satır kazanır (deterministik).
     * @param int[] $weights
     * @return int[]
     */
    public static function allocate(int $total, array $weights): array
    {
        $weights = array_values($weights);
        $sum = array_sum($weights);
        if ($total === 0 || $sum === 0) {
            return array_fill(0, count($weights), 0);
        }
        $shares = [];
        $remainders = [];
        foreach ($weights as $i => $w) {
            $shares[$i] = intdiv($total * $w, $sum);
            $remainders[$i] = ($total * $w) % $sum;
        }
        $left = $total - array_sum($shares);
        arsort($remainders, SORT_NUMERIC);
        // arsort eşitlikte sırayı korur (PHP 8+ stable sort)
        foreach (array_keys($remainders) as $i) {
            if ($left-- <= 0) break;
            $shares[$i]++;
        }
        return $shares;
    }
}
