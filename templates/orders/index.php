<?php
$approvalMode = $approvalMode ?? false;
$title = $approvalMode ? 'Patron Onayı Bekleyen Siparişler' : 'Siparişler';
?>
<?php ob_start(); ?><?php if (can('orders.create')): ?><a href="<?= e(route('orders.create')) ?>" class="btn-primary">+ Yeni sipariş</a><?php endif; ?><?php $actions = ob_get_clean(); ?>
<?php if (!$approvalMode): ?>
<form class="card p-3 mb-4 flex gap-2"><select name="durum" class="input w-auto"><option value="">Tüm durumlar</option><?php foreach (\App\Models\Order::STATUSES as $k => $v): ?><option value="<?= e($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select><button class="btn-ghost">Filtrele</button></form>
<?php endif; ?>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>No</th><th>Tarih</th><th>Cari</th><th>Satışçı</th><th>Kaynak</th><th>Durum</th><th class="num">Tutar</th><?php if ($approvalMode): ?><th>Gerekçe</th><th></th><?php endif; ?></tr></thead>
    <tbody><?php foreach ($orders->items as $o): ?>
        <tr><td><a class="font-medium hover:underline" href="<?= e(route('orders.show', $o)) ?>"><?= e($o['number']) ?></a></td><td><?= e(Fmt::date($o['order_date'])) ?></td><td><?= e($o['account_name']) ?></td>
            <td><?= e($o['salesperson_name']) ?></td><td><?= $o['source'] === 'mobile' ? 'Mobil' : 'Web' ?></td><td><?= \App\Core\View::partial('partials/status', ['status' => $o['status']]) ?></td><td class="num"><?= e(Fmt::tl((int) $o['total'])) ?></td>
            <?php if ($approvalMode): ?><td class="text-xs text-amber-800"><?= e($o['approval_reason']) ?></td>
                <td class="whitespace-nowrap"><form method="POST" action="<?= e(route('orders.approve', $o)) ?>" class="inline"><?= csrf_field() ?><button name="karar" value="onay" class="btn-ok py-1">Onayla</button> <button name="karar" value="red" class="btn-danger py-1">Reddet</button></form></td><?php endif; ?></tr>
    <?php endforeach; ?>
    <?php if (!$orders->items): ?><tr><td colspan="9" class="text-stone-500">Kayıt yok.</td></tr><?php endif; ?></tbody></table></div>
<?= $orders->links() ?>
