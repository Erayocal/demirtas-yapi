<?php $title = 'Alış faturaları';
if (can('purchases.manage')) { ob_start(); ?><a class="btn-primary" href="<?= e(route('purchases.create')) ?>">Alış faturası gir</a><?php $actions = ob_get_clean(); } ?>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Kayıt no</th><th>Tedarikçi fatura no</th><th>Tarih</th><th>Vade</th><th>Tedarikçi</th><th class="num">Matrah</th><th class="num">KDV</th><th class="num">Toplam</th></tr></thead>
    <tbody><?php foreach ($invoices->items as $i): ?>
        <tr><td><a class="font-mono hover:underline" href="<?= e(route('invoices.show', $i)) ?>"><?= e($i['number']) ?></a></td><td><?= e($i['supplier_document_no']) ?></td>
            <td><?= e(Fmt::date($i['issue_date'])) ?></td><td><?= e(Fmt::date($i['due_date'])) ?></td><td><?= e($i['account_name']) ?></td>
            <td class="num"><?= e(Fmt::tl((int) $i['tax_base_total'])) ?></td><td class="num"><?= e(Fmt::tl((int) $i['vat_total'])) ?></td><td class="num font-medium"><?= e(Fmt::tl((int) $i['grand_total'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$invoices->items): ?><tr><td colspan="8" class="text-stone-500">Henüz alış faturası yok.</td></tr><?php endif; ?></tbody></table></div>
<?= $invoices->links() ?>
