<?php

namespace App\Services;

use App\Domain\Support\Quantity;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Depolar arası transfer ve sayım.
 * Hiçbir stok miktarı "üzerine yazılmaz"; her işlem hareket satırı üretir.
 */
final class StockService
{
    /** Transfer = kaynaktan çıkış + hedefe giriş, aynı transfer_group ile bağlı. Toplam stok değişmez. */
    public function transfer(Product $product, int $fromId, int $toId, string $qty, string $unit, User $by, ?string $note = null): string
    {
        if ($fromId === $toId) throw new SalesException('Kaynak ve hedef depo aynı olamaz');
        $base = $product->converter()->convert(Quantity::toMilli($qty), $unit, $product->unit);
        if ($base <= 0) throw new SalesException('Miktar pozitif olmalı');

        return DB::transaction(function () use ($product, $fromId, $toId, $base, $by, $note) {
            // Eşzamanlı iki transferin aynı stoğu iki kez taşımaması için ürün satırını kilitle
            Product::whereKey($product->id)->lockForUpdate()->first();
            $available = $product->stock($fromId);
            if ($base > $available) {
                throw new SalesException('Kaynak depoda yeterli stok yok (mevcut ' . Quantity::fromMilli($available) . " {$product->unit})");
            }
            $group = (string) Str::uuid();
            foreach ([[$fromId, -$base, 'transfer_out'], [$toId, $base, 'transfer_in']] as [$wh, $q, $type]) {
                StockMovement::create([
                    'product_id' => $product->id, 'warehouse_id' => $wh, 'qty' => $q, 'type' => $type,
                    'moved_at' => now(), 'transfer_group' => $group, 'note' => $note, 'user_id' => $by->id,
                ]);
            }
            return $group;
        });
    }

    /** Sayım: sayılan miktar ile sistem arasındaki fark kadar düzeltme hareketi. */
    public function count(Product $product, int $warehouseId, string $countedQty, User $by): ?StockMovement
    {
        return DB::transaction(function () use ($product, $warehouseId, $countedQty, $by) {
            Product::whereKey($product->id)->lockForUpdate()->first();
            $counted = Quantity::toMilli($countedQty);
            if ($counted < 0) throw new SalesException('Sayım miktarı negatif olamaz');
            $diff = $counted - $product->stock($warehouseId);
            if ($diff === 0) return null;
            return StockMovement::create([
                'product_id' => $product->id, 'warehouse_id' => $warehouseId, 'qty' => $diff, 'type' => 'count_adjustment',
                'moved_at' => now(), 'note' => 'Sayım farkı (sayılan ' . Quantity::fromMilli($counted) . ')', 'user_id' => $by->id,
            ]);
        });
    }

    /** Kritik seviyenin altındaki ürünler (iki depo toplamı). */
    public function criticalProducts()
    {
        $totals = DB::table('stock_movements')->select('product_id', DB::raw('SUM(qty) as total'))->groupBy('product_id');
        return Product::query()
            ->whereNotNull('critical_stock')
            ->leftJoinSub($totals, 's', 's.product_id', '=', 'products.id')
            ->whereRaw('COALESCE(s.total, 0) <= products.critical_stock')
            ->select('products.*', DB::raw('COALESCE(s.total, 0) as total_stock'))
            ->orderByRaw('COALESCE(s.total, 0) - products.critical_stock');
    }
}
