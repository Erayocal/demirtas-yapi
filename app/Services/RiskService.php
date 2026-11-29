<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Order;
use App\Models\Payment;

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
    public function exposure(Account $account, ?int $excludeOrderId = null): int
    {
        $balance = $account->balance();

        $cheques = (int) Payment::where('account_id', $account->id)->where('direction', 'in')
            ->where('method', 'cheque')->where('cheque_status', 'portfolio')->sum('amount');

        $openOrders = 0;
        Order::where('account_id', $account->id)
            ->whereIn('status', ['approved', 'partially_shipped', 'pending_approval'])
            ->when($excludeOrderId, fn ($q) => $q->where('id', '!=', $excludeOrderId))
            ->with('lines')->get()
            ->each(function (Order $o) use (&$openOrders) {
                if ($o->status === 'pending_approval') return;       // onaylanmamış sipariş riske girmez
                $orderBase = max(1, $o->lines->sum('base_qty'));
                $remaining = $o->lines->sum(fn ($l) => $l->remainingBaseQty());
                // Kalan oranı kadar sipariş toplamı (kısmi sevklerde faturalanan kısım bakiyeye zaten girmiştir)
                $openOrders += intdiv($o->total * $remaining, $orderBase);
            });

        return $balance + $cheques + $openOrders;
    }

    /**
     * Sipariş onaya düşmeli mi? null = gerek yok, string = gerekçe.
     */
    public function approvalReason(Account $account, int $orderTotal): ?string
    {
        if ($account->cash_only) {
            return 'Cari peşin çalışıyor (vadeli satış kapalı)';
        }
        if ($account->risk_unlimited) {
            return null;
        }
        $limit = (int) $account->risk_limit;
        $after = $this->exposure($account) + $orderTotal;
        if ($after > $limit) {
            return sprintf('Risk limiti aşılıyor: limit %s TL, sipariş sonrası risk %s TL',
                number_format($limit / 100, 2, ',', '.'), number_format($after / 100, 2, ',', '.'));
        }
        return null;
    }
}
