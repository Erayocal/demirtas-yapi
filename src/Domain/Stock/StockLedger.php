<?php

namespace App\Domain\Stock;

/**
 * Stok asla doğrudan "güncellenmez"; her değişiklik bir hareket satırıdır
 * (açılış, giriş, çıkış, transfer çıkış/giriş, sayım farkı).
 * Herhangi bir tarihteki stok = o tarihe kadarki hareketlerin toplamı.
 * Veritabanında aynı sorgu: SUM(qty) WHERE product_id=? AND warehouse_id=? AND moved_at <= ?
 */
final class StockLedger
{
    /** @param array<int, array{warehouse: string, qty: int, date: string}> $movements  qty milli, işaretli */
    public static function balanceAt(array $movements, string $warehouse, string $date): int
    {
        $sum = 0;
        foreach ($movements as $m) {
            if ($m['warehouse'] === $warehouse && $m['date'] <= $date) {
                $sum += $m['qty'];
            }
        }
        return $sum;
    }

    /**
     * Transfer = iki hareket: kaynaktan çıkış, hedefe giriş. Toplam stok değişmez.
     * @return array<int, array{warehouse: string, qty: int, date: string, type: string}>
     */
    public static function transfer(string $from, string $to, int $qtyMilli, string $date): array
    {
        if ($qtyMilli <= 0) throw new \InvalidArgumentException('Transfer miktarı pozitif olmalı');
        if ($from === $to) throw new \InvalidArgumentException('Aynı depoya transfer yapılamaz');
        return [
            ['warehouse' => $from, 'qty' => -$qtyMilli, 'date' => $date, 'type' => 'transfer_out'],
            ['warehouse' => $to, 'qty' => $qtyMilli, 'date' => $date, 'type' => 'transfer_in'],
        ];
    }
}
