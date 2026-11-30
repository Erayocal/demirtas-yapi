<?php

namespace App\Services;

use App\Core\Db;
use App\Models\Account;

/**
 * Müşteri risk hesabı.
 *
 *   Risk = cari bakiye
 *        + portföydeki (henüz tahsil edilmemiş) müşteri çekleri
 *        + onaylı ama henüz faturalanmamış sipariş tutarları
 *
 * Çek alındığında cari alacaklanır ama para henüz gelmemiştir; çek karşılıksız çıkabilir.
 * Bu yüzden çek vadesi gelip tahsil edilene kadar risk sayılır (Türkiye ticari uygulaması).
 */
final class RiskService
{
    public function exposure(array $account, ?int $excludeOrderId = null): int
    {
        $id = (int) $account['id'];
        $balance = Account::balance($id);
        $cheques = Db::int("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE account_id = ? AND direction = 'in'
            AND method = 'cheque' AND cheque_status = 'portfolio'", [$id]);
        // Onaylı siparişlerin kalan (sevk edilmemiş) oranı kadar tutarı. Onay bekleyen sipariş riske girmez.
        $orders = Db::all("SELECT o.id, o.total, SUM(l.base_qty) AS base, SUM(l.base_qty - l.shipped_base_qty) AS remaining
            FROM orders o JOIN order_lines l ON l.order_id = o.id
            WHERE o.account_id = ? AND o.status IN ('approved', 'partially_shipped') AND o.id <> ?
            GROUP BY o.id, o.total", [$id, $excludeOrderId ?? 0]);
        $open = 0;
        foreach ($orders as $o) {
            $open += intdiv((int) $o['total'] * (int) $o['remaining'], max(1, (int) $o['base']));
        }
        return $balance + $cheques + $open;
    }

    /** Sipariş onaya düşmeli mi? null = gerek yok, string = gerekçe. */
    public function approvalReason(array $account, int $orderTotal): ?string
    {
        if ($account['cash_only']) {
            return 'Cari peşin çalışıyor (vadeli satış kapalı)';
        }
        if ($account['risk_unlimited']) {
            return null;
        }
        $limit = (int) $account['risk_limit'];
        $after = $this->exposure($account) + $orderTotal;
        if ($after > $limit) {
            return sprintf('Risk limiti aşılıyor: limit %s TL, sipariş sonrası risk %s TL',
                number_format($limit / 100, 2, ',', '.'), number_format($after / 100, 2, ',', '.'));
        }
        return null;
    }
}
