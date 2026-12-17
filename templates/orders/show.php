<?php
use App\Models\Order;
$title = 'Sipariş ' . $order['number'];
$uninvoiced = count(array_filter($dispatches, fn ($d) => $d['invoice_id'] === null));
$shippable = Order::isShippable($order);
$lineTotals = array_values($totals->lines);
?>
<div class="flex flex-wrap items-center gap-3 mb-4">
    <?= \App\Core\View::partial('partials/status', ['status' => $order['status']]) ?>
    <span class="text-sm text-stone-600"><a class="hover:underline font-medium" href="<?= e(route('accounts.show', $account)) ?>"><?= e($account['name']) ?></a> · <?= e(Fmt::date($order['order_date'])) ?> · <?= e($salesperson ?? '—') ?> · <?= $order['source'] === 'mobile' ? 'Mobil' : 'Web' ?></span>
</div>
<?php if (can('orders.cancel') && in_array($order['status'], ['pending_approval', 'approved', 'partially_shipped'], true)): ?>
    <details class="mb-4"><summary class="text-sm text-red-700 cursor-pointer">Siparişi iptal et<?= $order['status'] === 'partially_shipped' ? ' (sevk edilmeyen kısım)' : '' ?></summary>
        <form method="POST" action="<?= e(route('orders.cancel', $order)) ?>" class="flex flex-wrap gap-2 mt-2" data-confirm="Sipariş iptal edilecek. Devam?"><?= csrf_field() ?>
            <input name="gerekce" class="input max-w-md" placeholder="İptal gerekçesi (zorunlu)" required minlength="3" maxlength="200"><button class="btn-danger">İptal et</button></form></details>
<?php endif; ?>
<?php if ($order['status'] === 'pending_approval'): ?>
    <div class="card card-b mb-4 border-amber-300 bg-amber-50 flex flex-wrap items-center justify-between gap-3">
        <div class="text-sm text-amber-900"><b>Patron onayı gerekiyor:</b> <?= e($order['approval_reason']) ?></div>
        <?php if (can('orders.approve')): ?><form method="POST" action="<?= e(route('orders.approve', $order)) ?>" class="flex gap-2"><?= csrf_field() ?><button name="karar" value="onay" class="btn-ok">Onayla</button><button name="karar" value="red" class="btn-danger">Reddet</button></form><?php endif; ?>
    </div>
<?php endif; ?>

<form method="POST" action="<?= e(route('orders.dispatch', $order)) ?>" class="card overflow-x-auto mb-6"><?= csrf_field() ?>
    <div class="card-h">Satırlar
        <?php if ($shippable && can('dispatches.create')): ?><span class="flex gap-2 items-center text-sm font-normal">
                <select name="warehouse_id" class="input w-auto py-1"><?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>" <?= (int) $w['id'] === (int) $order['warehouse_id'] ? 'selected' : '' ?>><?= e($w['code']) ?></option><?php endforeach; ?></select>
                <button class="btn-primary py-1">Seçilen miktarları sevk et (irsaliye)</button></span><?php endif; ?>
    </div>
    <table class="tbl"><thead><tr><th>Ürün</th><th class="num">Sipariş</th><th class="num">Sevk edilen</th><th class="num">Kalan</th><th class="num">Birim fiyat</th><th class="num">İsk.</th><th class="num">KDV</th><th class="num">Net</th><?php if ($shippable): ?><th class="num">Bugün sevk</th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($lines as $i => $l): $rem = $l['remaining_qty']; $t = $lineTotals[$i]; ?>
        <tr><td><?= e($l['product_code']) ?> · <?= e($l['product_name']) ?></td><td class="num"><?= e(Fmt::qty((int) $l['qty'])) ?> <?= e($l['unit']) ?></td><td class="num"><?= e(Fmt::qty($l['shipped_qty'])) ?></td>
            <td class="num <?= $rem > 0 ? 'font-medium' : 'text-stone-400' ?>"><?= e(Fmt::qty($rem)) ?></td><td class="num"><?= e(Fmt::tl((int) $l['unit_price'])) ?></td>
            <td class="num"><?= $l['discount_bp'] ? '%' . e(rtrim(rtrim(number_format($l['discount_bp'] / 100, 2, ',', ''), '0'), ',')) : '' ?></td><td class="num">%<?= e($l['vat_rate']) ?></td><td class="num"><?= e(Fmt::tl($t->gross - $t->lineDiscount)) ?></td>
            <?php if ($shippable): ?><td class="num"><?php if ($rem > 0): ?><input name="qty[<?= e($l['id']) ?>]" class="input w-24 text-right py-1" inputmode="decimal" placeholder="<?= e(Fmt::qty($rem)) ?>"><?php endif; ?></td><?php endif; ?></tr>
    <?php endforeach; ?></tbody></table>
</form>

<div class="grid lg:grid-cols-2 gap-6">
    <div class="card"><div class="card-h">İrsaliyeler
        <?php if (can('invoices.create')): ?>
            <span class="flex gap-2">
            <?php if ($uninvoiced): ?><form method="POST" action="<?= e(route('orders.invoice', $order)) ?>" data-confirm="Faturalanmamış <?= e($uninvoiced) ?> irsaliye faturalanacak ve cari borçlanacak. Devam?"><?= csrf_field() ?><button class="btn-primary py-1">İrsaliyeleri faturala</button></form><?php endif; ?>
            <?php if ($shippable): ?><form method="POST" action="<?= e(route('orders.invoice', $order)) ?>" data-confirm="Kalan tüm miktar sevk edilip faturalanacak (stok düşer, cari borçlanır). Devam?"><?= csrf_field() ?><input type="hidden" name="tumunu_sevk_et" value="1"><button class="btn-ghost py-1">Kalanı sevk et + faturala</button></form><?php endif; ?>
            </span>
        <?php endif; ?></div>
        <table class="tbl"><tbody><?php foreach ($dispatches as $d): ?>
            <tr><td><?= e($d['number']) ?></td><td><?= e(Fmt::datetime($d['dispatched_at'])) ?></td><td><?= e($d['warehouse_code']) ?></td>
                <td><?php if ($d['invoice_id']): ?><?php if (can('invoices.view')): ?><a class="text-brand-700 hover:underline" href="<?= e(route('invoices.show', $d['invoice_id'])) ?>"><?= e($d['invoice_number']) ?></a><?php else: ?><?= e($d['invoice_number']) ?><?php endif; ?><?php else: ?><span class="badge bg-amber-100 text-amber-800">faturalanmadı</span><?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$dispatches): ?><tr><td class="text-stone-500">Henüz sevk yok.</td></tr><?php endif; ?></tbody></table>
    </div>
    <div class="card card-b text-sm space-y-1.5">
        <div class="flex justify-between"><span>Brüt</span><span class="tabular-nums"><?= e(Fmt::tl($totals->gross())) ?></span></div>
        <div class="flex justify-between"><span>Satır iskontoları</span><span class="tabular-nums">−<?= e(Fmt::tl($totals->lineDiscounts())) ?></span></div>
        <?php if ($totals->generalDiscount): ?><div class="flex justify-between"><span>Genel iskonto <?php if ($order['general_discount_type'] === 'pct'): ?>(%<?= e(rtrim(rtrim((string) $order['general_discount_value'], '0'), '.')) ?>)<?php endif; ?></span><span class="tabular-nums">−<?= e(Fmt::tl($totals->generalDiscount)) ?></span></div><?php endif; ?>
        <?php foreach ($totals->byVatRate as $r => $v): ?><div class="flex justify-between text-stone-600"><span>KDV %<?= e($r) ?> (matrah <?= e(Fmt::tl($v['base'])) ?>)</span><span class="tabular-nums"><?= e(Fmt::tl($v['vat'])) ?></span></div><?php endforeach; ?>
        <div class="flex justify-between font-semibold text-base border-t pt-2"><span>Genel toplam</span><span class="tabular-nums"><?= e(Fmt::tl($totals->grandTotal())) ?> ₺</span></div>
        <?php if ($order['note']): ?><p class="text-stone-600 pt-2 border-t"><?= e($order['note']) ?></p><?php endif; ?>
    </div>
</div>
