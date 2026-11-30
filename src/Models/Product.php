<?php

namespace App\Models;

use App\Core\Db;
use App\Domain\Stock\UnitConverter;

final class Product
{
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
