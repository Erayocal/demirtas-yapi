<?php
$title = 'Patron Paneli';
$maxWeek = max(1, max(array_map(fn ($w) => $w['cheques'] + $w['invoices'], $forecast['weeks'])));
?>
<?php ob_start(); ?>
    <form method="GET" class="flex gap-2"><input type="date" name="tarih" value="<?= e($today) ?>" class="input w-auto"><button class="btn-ghost">Göster</button></form>
<?php $actions = ob_get_clean(); ?>
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="kpi"><div class="kpi-l">Bugünkü satış</div><div class="kpi-v"><?= e(Fmt::tl($daily['sales'])) ?> ₺</div><div class="text-xs text-stone-500"><?= e($daily['sales_count']) ?> fatura · ay: <?= e(Fmt::tl($daily['month_sales'])) ?> ₺</div></div>
    <div class="kpi"><div class="kpi-l">Bugünkü tahsilat</div><div class="kpi-v"><?= e(Fmt::tl($daily['collections'])) ?> ₺</div>
        <div class="text-xs text-stone-500"><?= e(implode(' · ', array_map(fn ($m, $v) => \App\Models\Payment::METHODS[$m] . ': ' . Fmt::tl($v), array_keys($daily['collections_by_method']), $daily['collections_by_method']))) ?></div></div>
    <a href="<?= e(route('reports.aging', null, ['tarih' => $today])) ?>" class="kpi hover:ring-2 ring-red-200 block">
        <div class="kpi-l">Vadesi geçen alacak</div><div class="kpi-v text-red-700"><?= e(Fmt::tl($aging['total'] - $aging['not_due'])) ?> ₺</div>
        <div class="text-xs text-stone-500"><?= e($overdueCount) ?> müşteri · 90+ gün: <?= e(Fmt::tl($aging['90_plus'])) ?> ₺</div></a>
    <a href="<?= e(route('orders.approvals')) ?>" class="kpi hover:ring-2 ring-amber-200 block">
        <div class="kpi-l">Onay bekleyen sipariş</div><div class="kpi-v <?= e($daily['orders_pending'] ? 'text-amber-600' : '') ?>"><?= e($daily['orders_pending']) ?></div>
        <div class="text-xs text-stone-500">risk limiti / peşin cari</div></a>
</div>

<div class="grid lg:grid-cols-5 gap-6 mb-6">
    <div class="card lg:col-span-3">
        <div class="card-h">Önümüzdeki 30 gün nakit girişi <span class="text-brand-700 tabular-nums"><?= e(Fmt::tl($forecast['total'])) ?> ₺</span></div>
        <div class="card-b space-y-3">
            <?php foreach ($forecast['weeks'] as $w): ?>
                <?php $sum = $w['cheques'] + $w['invoices']; ?>
                <div>
                    <div class="flex justify-between text-xs text-stone-600 mb-1"><span><?= e(Fmt::date($w['from'])) ?> – <?= e(Fmt::date($w['to'])) ?></span><span class="tabular-nums font-medium"><?= e(Fmt::tl($sum)) ?> ₺</span></div>
                    <div class="flex h-3 rounded bg-stone-100 overflow-hidden">
                        <div class="bg-brand-600" style="width: <?= e($w['cheques'] / $maxWeek * 100) ?>%" title="Çek: <?= e(Fmt::tl($w['cheques'])) ?>"></div>
                        <div class="bg-sky-500" style="width: <?= e($w['invoices'] / $maxWeek * 100) ?>%" title="Açık fatura: <?= e(Fmt::tl($w['invoices'])) ?>"></div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="flex gap-4 text-xs text-stone-500 pt-1"><span><span class="inline-block w-2.5 h-2.5 bg-brand-600 rounded-sm"></span> Çek vadeleri</span><span><span class="inline-block w-2.5 h-2.5 bg-sky-500 rounded-sm"></span> Vadesi gelen açık faturalar</span></div>
            <p class="text-xs text-stone-500 border-t pt-3">Vadesi geçmiş <?= e(Fmt::tl($forecast['overdue'])) ?> ₺ alacak tarihe bağlanamadığı için tahmine dahil edilmedi. Tahsilatlar faturalara FIFO ile düşülür; çekle kapanan fatura ikinci kez sayılmaz.</p>
        </div>
    </div>
    <div class="card lg:col-span-2">
        <div class="card-h">Yaşlandırma</div>
        <div class="card-b">
            <?php foreach (['not_due' => 'Vadesi gelmemiş', '0_30' => '0–30 gün', '31_60' => '31–60 gün', '61_90' => '61–90 gün', '90_plus' => '90+ gün'] as $k => $l): ?>
                <div class="flex justify-between py-1.5 border-b border-stone-100 text-sm"><span><?= e($l) ?></span><span class="tabular-nums <?= e($k === '90_plus' ? 'text-red-700 font-semibold' : '') ?>"><?= e(Fmt::tl($aging[$k])) ?> ₺</span></div>
            <?php endforeach; ?>
            <div class="flex justify-between pt-2 text-sm font-semibold"><span>Toplam açık alacak</span><span class="tabular-nums"><?= e(Fmt::tl($aging['total'])) ?> ₺</span></div>
        </div>
    </div>
</div>

<div class="grid lg:grid-cols-2 gap-6">
    <div class="card">
        <div class="card-h">Vadesi geçen ilk 10 müşteri <a class="text-sm text-brand-700" href="<?= e(route('reports.aging')) ?>">Tümü →</a></div>
        <table class="tbl"><thead><tr><th>Cari</th><th class="num">Vadesi geçen</th><th class="num">90+</th></tr></thead><tbody>
        <?php foreach ($overdueTop as $r): ?>
            <tr><td><a class="hover:underline" href="<?= e(route('accounts.show', $r['account'])) ?>"><?= e($r['account']['name']) ?></a> <?php if ($r['account']['sales_blocked']): ?><span class="badge bg-red-100 text-red-800">bloke</span><?php endif; ?></td>
                <td class="num"><?= e(Fmt::tl($r['total'] - $r['buckets']['not_due'])) ?></td><td class="num text-red-700"><?= e(Fmt::tl($r['buckets']['90_plus'])) ?></td></tr>
        <?php endforeach; ?><?php if (!$overdueTop): ?><tr><td colspan="3" class="text-stone-500">Vadesi geçen alacak yok.</td></tr><?php endif; ?>
        </tbody></table>
    </div>
    <div class="card">
        <div class="card-h">Bu ay ürün kârlılığı <span class="text-sm font-normal text-stone-500">ciro <?= e(Fmt::tl($profit['total_revenue'])) ?> · kâr <?= e(Fmt::tl($profit['total_profit'])) ?></span></div>
        <table class="tbl"><thead><tr><th>Ürün</th><th class="num">Net satış</th><th class="num">Kâr</th><th class="num">Marj</th></tr></thead><tbody>
        <?php foreach ($profit['top'] as $p): ?>
            <tr><td><?= e($p['code']) ?> · <?= e($p['name']) ?> <?php if ($p['missing_cost']): ?><span class="badge bg-amber-100 text-amber-800" title="Bazı satırlarda maliyet bilinmiyor">maliyet eksik</span><?php endif; ?></td>
                <td class="num"><?= e(Fmt::tl($p['revenue'])) ?></td><td class="num <?= e($p['profit'] < 0 ? 'text-red-700' : '') ?>"><?= e(Fmt::tl($p['profit'])) ?></td><td class="num"><?= e($p['margin'] !== null ? '%'.number_format($p['margin'], 1, ',', '.') : '—') ?></td></tr>
        <?php endforeach; ?><?php if (!$profit['top']): ?><tr><td colspan="4" class="text-stone-500">Bu ay kesilmiş fatura yok.</td></tr><?php endif; ?>
        </tbody></table>
        <?php if ($profit['losers']): ?><div class="px-5 py-3 text-sm text-red-700 border-t">Zararına satılan <?= e(count($profit['losers'])) ?> ürün var.</div><?php endif; ?>
    </div>
</div>
