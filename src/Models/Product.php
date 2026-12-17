<?php

namespace App\Models;

use App\Core\Db;
use App\Domain\Stock\UnitConverter;

final class Product
{
    /** Bölünemeyen birimler: 1,5 torba / 2,3 adet satılamaz, sevk ve transfer edilemez. */
    public const WHOLE_UNITS = ['ADET', 'TORBA', 'KOVA', 'KUTU', 'PAKET', 'RULO', 'MAKARA', 'BOY', 'PALET'];
    /** Taşma ve yazım hatasına karşı üst sınırlar (milli-birim / kuruş) */
    public const MAX_QTY_MILLI = 1_000_000_000;      // 1.000.000 birim
    public const MAX_PRICE_KURUS = 1_000_000_000;    // 10.000.000 TL

    public static function isWhole(string $unit): bool
    {
        return in_array(mb_strtoupper($unit), self::WHOLE_UNITS, true);
    }

    /**
     * Bölünemeyen birim kuralı. $qtyMilli girilen birimdeki miktar, $baseMilli temel birimdeki karşılığı.
     * Örn. 50 kg'lık torbadan 25 KG satmak = yarım torba -> reddedilir.
     */
    public static function assertWholeQuantity(array $p, string $unit, int $qtyMilli, int $baseMilli): void
    {
        if (self::isWhole($unit) && $qtyMilli % 1000 !== 0) {
            throw new \App\Services\SalesException("{$p['code']}: " . mb_strtoupper($unit) . ' bölünemez, tam sayı girin');
        }
        if (self::isWhole($p['unit']) && $baseMilli % 1000 !== 0) {
            throw new \App\Services\SalesException("{$p['code']}: miktar tam {$p['unit']} etmiyor (ürün {$p['unit']} olarak stoklanıyor, bölünemez)");
        }
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM products WHERE id = ? AND deleted_at IS NULL', [$id]);
    }

    /** @return array<string, array{0:int,1:int}> ek birim => [pay, payda] */
    public static function units(int $productId): array
    {
        $out = [];
        foreach (Db::all('SELECT unit, factor_num, factor_den FROM product_units WHERE product_id = ? ORDER BY id', [$productId]) as $u) {
            $out[$u['unit']] = [(int) $u['factor_num'], (int) $u['factor_den']];
        }
        return $out;
    }

    public static function converter(array $p): UnitConverter
    {
        return new UnitConverter($p['unit'], self::units((int) $p['id']));
    }

    /** Stok (milli, temel birim). Depo ve tarih verilirse o depoda o andaki miktar. */
    public static function stock(int $productId, ?int $warehouseId = null, ?string $at = null): int
    {
        $sql = 'SELECT COALESCE(SUM(qty), 0) FROM stock_movements WHERE product_id = ?';
        $p = [$productId];
        if ($warehouseId) { $sql .= ' AND warehouse_id = ?'; $p[] = $warehouseId; }
        if ($at) { $sql .= ' AND moved_at <= ?'; $p[] = $at; }
        return Db::int($sql, $p);
    }

    /** @return string[] satılabilir birimler (temel + ek) */
    public static function sellableUnits(array $p): array
    {
        return array_merge([$p['unit']], array_keys(self::units((int) $p['id'])));
    }
}
