<?php $title = 'Faturalar'; ?>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Fatura no</th><th>Tarih</th><th>Vade</th><th>Cari</th><th class="num">Matrah</th><th class="num">KDV</th><th class="num">Toplam</th><th></th></tr></thead>
    <tbody><?php foreach ($invoices->items as $i): ?>
        <tr><td><a class="font-mono hover:underline" href="<?= e(route('invoices.show', $i)) ?>"><?= e($i['number']) ?></a><?= $i['direction'] === 'return' ? ' <span class="badge bg-amber-100 text-amber-800">İade</span>' : ($i['direction'] === 'purchase' ? ' <span class="badge bg-sky-100 text-sky-800">Alış</span>' : ($i['direction'] === 'p_return' ? ' <span class="badge bg-sky-100 text-sky-800">Alış iadesi</span>' : '')) ?></td><td><?= e(Fmt::date($i['issue_date'])) ?></td><td><?= e(Fmt::date($i['due_date'])) ?></td>
            <td><?= e($i['account_name']) ?></td><td class="num"><?= e(Fmt::tl((int) $i['tax_base_total'])) ?></td><td class="num"><?= e(Fmt::tl((int) $i['vat_total'])) ?></td><td class="num font-medium"><?= e(Fmt::tl((int) $i['grand_total'])) ?></td>
            <td><?php if (in_array($i['direction'], ['sales', 'p_return'], true)): ?><a class="text-xs text-brand-700 hover:underline" href="<?= e(route('invoices.ubl', $i)) ?>">UBL-TR XML</a><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$invoices->items): ?><tr><td colspan="8" class="text-stone-500">Henüz fatura yok.</td></tr><?php endif; ?></tbody></table></div>
<?= $invoices->links() ?>
