<?php
$title = 'Alacak Yaşlandırma';
$t = $report['totals'];
$rows = $onlyOverdue ? array_filter($report['rows'], fn ($r) => $r['total'] - $r['buckets']['not_due'] > 0) : $report['rows'];
?>
<?php ob_start(); ?>
    <form class="flex flex-wrap gap-2 items-center"><input type="date" name="tarih" value="<?= e($asOf) ?>" class="input w-auto">
        <label class="text-sm flex items-center gap-1"><input type="checkbox" name="vadesi_gecen" value="1" <?= $onlyOverdue ? 'checked' : '' ?>> Sadece vadesi geçenler</label>
        <button class="btn-ghost">Uygula</button></form>
<?php $actions = ob_get_clean(); ?>
<p class="text-sm text-stone-600 mb-4">Gün sayısı vade tarihinden itibaren. Tahsilatlar en eski vadeli borçtan başlayarak düşülür (FIFO). Rapor tarihi: <?= e(Fmt::date($asOf)) ?></p>
<div class="card overflow-x-auto">
<table class="tbl">
    <thead><tr><th>Cari</th><th>Satışçı</th><th class="num">Vadesi gelmemiş</th><th class="num">0–30</th><th class="num">31–60</th><th class="num">61–90</th><th class="num">90+</th><th class="num">Toplam</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $a = $r['account']; ?>
        <tr><td><a class="hover:underline" href="<?= e(route('accounts.show', $a)) ?>"><?= e($a['code']) ?> · <?= e($a['name']) ?></a>
                <?php if ($a['sales_blocked']): ?><span class="badge bg-red-100 text-red-800">bloke</span><?php endif; ?>
                <?php if ($r['advance']): ?><span class="badge bg-emerald-100 text-emerald-800" title="Faturalara karşılık gelmeyen fazla tahsilat">avans <?= e(Fmt::tl($r['advance'])) ?></span><?php endif; ?></td>
            <td><?= e($a['salesperson_name']) ?></td>
            <?php foreach (['not_due', '0_30', '31_60', '61_90', '90_plus'] as $k): ?><td class="num <?= $k === '90_plus' && $r['buckets'][$k] ? 'text-red-700 font-medium' : '' ?>"><?= $r['buckets'][$k] ? e(Fmt::tl($r['buckets'][$k])) : '' ?></td><?php endforeach; ?>
            <td class="num font-medium"><?= e(Fmt::tl($r['total'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="font-semibold bg-stone-50"><td colspan="2" class="px-3 py-2">Toplam (<?= count($rows) ?> cari)</td>
        <?php foreach (['not_due', '0_30', '31_60', '61_90', '90_plus', 'total'] as $k): ?><td class="num px-3 py-2"><?= e(Fmt::tl($t[$k])) ?></td><?php endforeach; ?></tr></tfoot>
</table>
</div>
