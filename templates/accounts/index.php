<?php $title = 'Cariler'; ?>
<?php ob_start(); ?>
    <?php if (can('accounts.manage')): ?><a href="<?= e(route('accounts.create')) ?>" class="btn-primary">+ Yeni cari</a><?php endif; ?>
<?php $actions = ob_get_clean(); ?>
<form class="card p-3 mb-4 flex flex-wrap gap-2">
    <input name="q" value="<?= e($q) ?>" placeholder="Ünvan, kod veya VKN" class="input max-w-xs">
    <select name="type" class="input w-auto"><option value="">Tümü</option>
        <option value="customer" <?= $type === 'customer' ? 'selected' : '' ?>>Müşteri</option>
        <option value="supplier" <?= $type === 'supplier' ? 'selected' : '' ?>>Tedarikçi</option></select>
    <button class="btn-ghost">Ara</button>
</form>
<div class="card overflow-x-auto">
<table class="tbl">
    <thead><tr><th>Kod</th><th>Ünvan</th><th>Tip</th><th>İl</th><th>Satışçı</th><th class="num">Bakiye (TL)</th><th class="num">Risk limiti</th></tr></thead>
    <tbody>
    <?php foreach ($accounts->items as $a): ?>
        <tr>
            <td class="font-mono text-xs"><?= e($a['code']) ?></td>
            <td><a href="<?= e(route('accounts.show', $a)) ?>" class="font-medium hover:underline"><?= e($a['name']) ?></a>
                <?php if ($a['sales_blocked']): ?><span class="badge bg-red-100 text-red-800">bloke</span><?php endif; ?>
                <?php if (!$a['is_active']): ?><span class="badge bg-stone-200">pasif</span><?php endif; ?>
                <?php if ($a['cash_only']): ?><span class="badge bg-amber-100 text-amber-800">peşin</span><?php endif; ?>
                <?php if ($a['currency'] !== 'TRY'): ?><span class="badge bg-sky-100 text-sky-800"><?= e($a['currency']) ?></span><?php endif; ?></td>
            <td><?= $a['type'] === 'customer' ? 'Müşteri' : 'Tedarikçi' ?></td>
            <td><?= e($a['city']) ?></td>
            <td><?= e($a['salesperson_name']) ?></td>
            <td class="num <?= (int) $a['balance'] > 0 ? '' : 'text-emerald-700' ?>"><?= e(Fmt::balance((int) $a['balance'])) ?></td>
            <td class="num"><?= $a['type'] === 'customer' ? e($a['risk_unlimited'] ? 'limitsiz' : Fmt::tl($a['risk_limit'] === null ? null : (int) $a['risk_limit'])) : '' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?= $accounts->links() ?>
