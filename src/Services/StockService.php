<?php

namespace App\Services;

use App\Core\Db;
use App\Domain\Support\Quantity;
use App\Models\Product;

/**
 * Depolar arası transfer ve sayım.
 * Hiçbir stok miktarı "üzerine yazılmaz"; her işlem hareket satırı üretir.
 */
final class StockService
{
    /** Transfer = kaynaktan çıkış + hedefe giriş, aynı transfer_group ile bağlı. Toplam stok değişmez. */
    public function transfer(array $product, int $fromId, int $toId, string $qty, string $unit, array $by, ?string $note = null): string
    {
        if ($fromId === $toId) throw new SalesException('Kaynak ve hedef depo aynı olamaz');
        $base = Product::converter($product)->convert(Quantity::toMilli($qty), $unit, $product['unit']);
        if ($base <= 0) throw new SalesException('Miktar pozitif olmalı');

        return Db::transaction(function () use ($product, $fromId, $toId, $base, $by, $note) {
            // Eşzamanlı iki transferin aynı stoğu iki kez taşımaması için ürün satırını kilitle
            Db::find('products', (int) $product['id'], true);
            $available = Product::stock((int) $product['id'], $fromId);
            if ($base > $available) {
                throw new SalesException('Kaynak depoda yeterli stok yok (mevcut ' . Quantity::fromMilli($available) . " {$product['unit']})");
            }
            $group = uuid4();
            foreach ([[$fromId, -$base, 'transfer_out'], [$toId, $base, 'transfer_in']] as [$wh, $q, $type]) {
                Db::insert('stock_movements', [
                    'product_id' => (int) $product['id'], 'warehouse_id' => $wh, 'qty' => $q, 'type' => $type,
                    'moved_at' => Db::now(), 'transfer_group' => $group, 'note' => $note, 'user_id' => (int) $by['id'],
                ]);
            }
            return $group;
        });
    }

    /** Sayım: sayılan miktar ile sistem arasındaki fark kadar düzeltme hareketi. */
    public function count(array $product, int $warehouseId, string $countedQty, array $by): ?int
    {
        return Db::transaction(function () use ($product, $warehouseId, $countedQty, $by) {
            Db::find('products', (int) $product['id'], true);
            $counted = Quantity::toMilli($countedQty);
            if ($counted < 0) throw new SalesException('Sayım miktarı negatif olamaz');
            $diff = $counted - Product::stock((int) $product['id'], $warehouseId);
            if ($diff === 0) return null;
            return Db::insert('stock_movements', [
                'product_id' => (int) $product['id'], 'warehouse_id' => $warehouseId, 'qty' => $diff, 'type' => 'count_adjustment',
                'moved_at' => Db::now(), 'note' => 'Sayım farkı (sayılan ' . Quantity::fromMilli($counted) . ')', 'user_id' => (int) $by['id'],
            ]);
        });
    }

    /** Kritik seviyenin altındaki ürünler (iki depo toplamı). */
    public function criticalProducts(): array
    {
        return Db::all('SELECT p.*, COALESCE(s.total, 0) AS total_stock, sup.name AS supplier_name
            FROM products p
            LEFT JOIN (SELECT product_id, SUM(qty) AS total FROM stock_movements GROUP BY product_id) s ON s.product_id = p.id
            LEFT JOIN accounts sup ON sup.id = p.supplier_account_id
            WHERE p.deleted_at IS NULL AND p.critical_stock IS NOT NULL AND COALESCE(s.total, 0) <= p.critical_stock
            ORDER BY COALESCE(s.total, 0) - p.critical_stock, p.code');
    }
}
