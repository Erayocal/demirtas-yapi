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
        [$qtyMilli, $base, $unit] = $this->toBase($product, $qty, $unit);
        Product::assertWholeQuantity($product, $unit, $qtyMilli, $base);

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

    /**
     * Mal kabul (tedarikçiden gelen ürün): stok girişi. Birim alış fiyatı girilirse ürünün maliyeti (son alış fiyatı)
     * güncellenir; kârlılık raporu geçmiş faturalarda fatura anındaki maliyeti kullandığı için geçmiş kâr değişmez.
     */
    public function receive(array $product, int $warehouseId, string $qty, string $unit, array $by, string $documentNo, ?string $unitCost = null): int
    {
        $documentNo = trim($documentNo);
        if ($documentNo === '') throw new SalesException('İrsaliye / fatura no zorunlu');
        [$qtyMilli, $base, $unit] = $this->toBase($product, $qty, $unit);
        Product::assertWholeQuantity($product, $unit, $qtyMilli, $base);
        $cost = null;
        if ($unitCost !== null && trim($unitCost) !== '') {
            $cost = \App\Domain\Support\Money::toKurus(str_replace(',', '.', trim($unitCost)));
            if ($cost <= 0 || $cost > Product::MAX_PRICE_KURUS) throw new SalesException('Birim alış fiyatı geçersiz');
        }
        return Db::transaction(function () use ($product, $warehouseId, $base, $qtyMilli, $unit, $by, $documentNo, $cost) {
            Db::find('products', (int) $product['id'], true);
            $id = Db::insert('stock_movements', [
                'product_id' => (int) $product['id'], 'warehouse_id' => $warehouseId, 'qty' => $base, 'type' => 'purchase',
                'moved_at' => Db::now(), 'note' => "Mal kabul $documentNo (" . Quantity::fromMilli($qtyMilli) . " $unit)", 'user_id' => (int) $by['id'],
            ]);
            if ($cost !== null) {
                // Girilen birimdeki fiyat temel birime çevrilir (1 TON fiyatı / 1000 = KG fiyatı)
                $perBase = \App\Domain\Support\Money::divRound($cost * $qtyMilli, $base);
                Db::update('products', (int) $product['id'], ['cost_price' => $perBase]);
            }
            return $id;
        });
    }

    /** Sayım: sayılan miktar ile sistem arasındaki fark kadar düzeltme hareketi. */
    public function count(array $product, int $warehouseId, string $countedQty, array $by): ?int
    {
        return Db::transaction(function () use ($product, $warehouseId, $countedQty, $by) {
            Db::find('products', (int) $product['id'], true);
            $counted = Quantity::toMilli($countedQty);
            if ($counted < 0) throw new SalesException('Sayım miktarı negatif olamaz');
            if ($counted > Product::MAX_QTY_MILLI) throw new SalesException('Sayım miktarı çok büyük');
            Product::assertWholeQuantity($product, $product['unit'], $counted, $counted);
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

    /** Girilen miktar + birim -> [girilen milli, temel milli, birim]. Tanımsız birim ve sınır dışı miktar iş kuralı hatasıdır (500 değil). */
    public function toBase(array $product, string $qty, string $unit): array
    {
        $unit = mb_strtoupper(trim($unit));
        if (!in_array($unit, Product::sellableUnits($product), true)) {
            throw new SalesException("'$unit' bu ürünün birimi değil (" . implode(', ', Product::sellableUnits($product)) . ')');
        }
        $milli = Quantity::toMilli($qty);
        if ($milli <= 0) throw new SalesException('Miktar pozitif olmalı');
        if ($milli > Product::MAX_QTY_MILLI) throw new SalesException('Miktar çok büyük');
        $base = Product::converter($product)->convert($milli, $unit, $product['unit']);
        if ($base <= 0) throw new SalesException('Miktar temel birimde sıfıra yuvarlanıyor');
        return [$milli, $base, $unit];
    }
}
