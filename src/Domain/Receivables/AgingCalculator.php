<?php

namespace App\Domain\Receivables;

/**
 * Alacak yaşlandırma.
 *
 * Kural: Cariye ait borçlandırıcı belgeler (fatura, açılış devri) ile alacaklandırıcı
 * hareketler (tahsilat, iade) FIFO eşleştirilir: her tahsilat EN ESKİ VADELİ açık borcu kapatır.
 * Kalan açık tutarlar, rapor tarihine göre VADEDEN BU YANA geçen gün sayısına göre dilimlenir:
 *   not_due (vadesi gelmemiş), 0-30, 31-60, 61-90, 90+
 * Vade = belge tarihi + vade günü. Vade günü 0 ise klasik "belge tarihine göre yaşlandırma" olur.
 */
final class AgingCalculator
{
    public const BUCKETS = ['not_due', '0_30', '31_60', '61_90', '90_plus'];

    /**
     * @param array<int, array{id?: mixed, due_date: string, amount: int}> $debits  kuruş, pozitif
     * @param int $totalCredits  cariye ait toplam alacak kaydı (tahsilat+iade), kuruş, pozitif
     * @return array{buckets: array<string,int>, open_items: array<int, array>, unapplied_credit: int}
     */
    public function age(array $debits, int $totalCredits, string $asOf): array
    {
        usort($debits, fn ($a, $b) => [$a['due_date'], $a['id'] ?? 0] <=> [$b['due_date'], $b['id'] ?? 0]);
        $asOfTs = new \DateTimeImmutable($asOf);
        $credit = $totalCredits;
        $buckets = array_fill_keys(self::BUCKETS, 0);
        $open = [];

        foreach ($debits as $d) {
            $remaining = $d['amount'];
            if ($credit > 0) {
                $applied = min($credit, $remaining);
                $remaining -= $applied;
                $credit -= $applied;
            }
            if ($remaining <= 0) continue;

            $days = (int) (new \DateTimeImmutable($d['due_date']))->diff($asOfTs)->format('%r%a');
            $bucket = self::bucketFor($days);
            $buckets[$bucket] += $remaining;
            $open[] = $d + ['remaining' => $remaining, 'days_overdue' => $days, 'bucket' => $bucket];
        }

        return ['buckets' => $buckets, 'open_items' => $open, 'unapplied_credit' => $credit];
    }

    public static function bucketFor(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue < 0 => 'not_due',
            $daysOverdue <= 30 => '0_30',
            $daysOverdue <= 60 => '31_60',
            $daysOverdue <= 90 => '61_90',
            default => '90_plus',
        };
    }
}
