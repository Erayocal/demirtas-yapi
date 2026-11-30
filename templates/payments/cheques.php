<?php $title = 'Çek Portföyü'; $labels = \App\Models\Payment::CHEQUE_STATUSES; ?>
<form class="card p-3 mb-4 flex gap-2"><select name="durum" class="input w-auto"><?php foreach ($labels + ['hepsi' => 'Hepsi'] as $k => $v): ?><option value="<?= e($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select><button class="btn-ghost">Filtrele</button></form>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Vade</th><th>Cari</th><th>Banka / no</th><th class="num">Tutar</th><th>Durum</th><th></th></tr></thead>
    <tbody><?php foreach ($cheques->items as $c): $late = $c['cheque_status'] === 'portfolio' && $c['cheque_due_date'] < date('Y-m-d'); ?>
        <tr><td class="<?= $late ? 'text-red-700 font-medium' : '' ?>"><?= e(Fmt::date($c['cheque_due_date'])) ?> <?php if ($late): ?><span class="badge bg-red-100 text-red-800">vadesi geldi</span><?php endif; ?></td>
            <td><a class="hover:underline" href="<?= e(route('accounts.show', $c['account_id'])) ?>"><?= e($c['account_name']) ?></a></td><td><?= e($c['cheque_bank']) ?> <?= e($c['cheque_number']) ?></td>
            <td class="num"><?= e(Fmt::tl((int) $c['amount'])) ?></td><td><?= e($labels[$c['cheque_status']] ?? '') ?></td>
            <td class="whitespace-nowrap"><?php if ($c['cheque_status'] === 'portfolio'): ?>
                <form method="POST" action="<?= e(route('cheques.settle', $c)) ?>" class="inline" data-confirm="Çek tahsil edildi olarak işaretlenecek."><?= csrf_field() ?><button name="sonuc" value="tahsil" class="btn-ok py-1">Tahsil edildi</button></form>
                <form method="POST" action="<?= e(route('cheques.settle', $c)) ?>" class="inline" data-confirm="Çek karşılıksız işaretlenecek ve cari yeniden borçlandırılacak."><?= csrf_field() ?><button name="sonuc" value="karsiliksiz" class="btn-danger py-1">Karşılıksız</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$cheques->items): ?><tr><td colspan="6" class="text-stone-500">Kayıt yok.</td></tr><?php endif; ?></tbody></table></div>
<?= $cheques->links() ?>
