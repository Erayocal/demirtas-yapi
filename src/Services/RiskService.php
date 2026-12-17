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
        // Henüz faturalanmamış sipariş tutarı riske girer: onaylı siparişin sevk edilmemiş kısmı
        // + sevk edilmiş ama faturası kesilmemiş kısım (mal müşteride, cari henüz borçlanmadı).
        // Onay bekleyen sipariş riske girmez (onaylanırsa girer). Kalan oranı satır TUTARINA göre ağırlıklanır:
        // aynı siparişte torba ve kg satırları varsa miktarları toplamak yanlış sonuç verir.
        $orders = Db::all("SELECT id, total, status FROM orders WHERE account_id = ?
            AND status IN ('approved', 'partially_shipped', 'shipped', 'closed') AND id <> ?", [$id, $excludeOrderId ?? 0]);
        $open = 0;
        if ($orders) {
            $ids = array_map(fn ($o) => (int) $o['id'], $orders);
            $uninvoiced = [];
            foreach (Db::all('SELECT dl.order_line_id, SUM(dl.base_qty) AS qty FROM dispatch_lines dl JOIN dispatches d ON d.id = dl.dispatch_id
                    WHERE d.invoice_id IS NULL AND d.order_id IN (' . Db::marks($ids) . ') GROUP BY dl.order_line_id', $ids) as $u) {
                $uninvoiced[$u['order_line_id']] = (int) $u['qty'];
            }
            $lines = [];
            foreach (Db::all('SELECT * FROM order_lines WHERE order_id IN (' . Db::marks($ids) . ')', $ids) as $l) $lines[$l['order_id']][] = $l;
            foreach ($orders as $o) {
                $openStatus = in_array($o['status'], ['approved', 'partially_shipped'], true);
                $value = 0; $openValue = 0;
                foreach ($lines[$o['id']] ?? [] as $l) {
                    // Oran hesabı: büyük tutarlarda tamsayı taşmasın diye kesir float, sonuç kuruşa yuvarlanır
                    $lineValue = (float) $l['unit_price'] * (int) $l['qty'] / 1000 * (10000 - (int) $l['discount_bp']) / 10000;
                    $base = max(1, (int) $l['base_qty']);
                    $pending = ($openStatus ? (int) $l['base_qty'] - (int) $l['shipped_base_qty'] : 0) + ($uninvoiced[$l['id']] ?? 0);
                    $value += $lineValue;
                    $openValue += $lineValue * min($pending, $base) / $base;
                }
                if ($value > 0) $open += (int) round((int) $o['total'] * ($openValue / $value));
            }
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
