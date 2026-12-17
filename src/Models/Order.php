<?php

namespace App\Models;

use App\Core\Db;
use App\Core\HttpException;

final class Order
{
    public const STATUSES = [
        'pending_approval' => 'Patron onayı bekliyor', 'approved' => 'Onaylı', 'partially_shipped' => 'Kısmi sevk',
        'shipped' => 'Sevk edildi', 'rejected' => 'Reddedildi', 'cancelled' => 'İptal', 'closed' => 'Kapatıldı (kalan iptal)',
    ];

    public static function find(int $id, bool $lock = false): ?array
    {
        return Db::find('orders', $id, $lock);
    }

    /** Satışçı yalnızca kendi siparişlerini görür */
    public static function findVisible(int $id, array $user): array
    {
        $o = self::find($id);
        if (!$o) throw new HttpException(404);
        if ($user['role'] === 'satisci' && (int) $o['salesperson_id'] !== (int) $user['id']) throw new HttpException(403);
        return $o;
    }

    public static function lines(int $orderId): array
    {
        return Db::all('SELECT l.*, p.code AS product_code, p.name AS product_name, p.unit AS product_unit
            FROM order_lines l JOIN products p ON p.id = l.product_id WHERE l.order_id = ? ORDER BY l.id', [$orderId]);
    }

    public static function remaining(array $line): int
    {
        return (int) $line['base_qty'] - (int) $line['shipped_base_qty'];
    }

    public static function isShippable(array $order): bool
    {
        return in_array($order['status'], ['approved', 'partially_shipped'], true);
    }
}
