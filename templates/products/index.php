<?php $title = 'Ürünler & Stok';
if (can('products.manage')) { ob_start(); ?><a class="btn-primary" href="<?= e(route('products.create')) ?>">Yeni ürün</a><?php $actions = ob_get_clean(); } ?>
<form class="card p-3 mb-4 flex flex-wrap gap-2">
    <input name="q" value="<?= e($q) ?>" placeholder="Ürün adı, kod veya barkod" class="input max-w-xs">
    <select name="kategori" class="input w-auto"><option value="">Tüm kategoriler</option><?php foreach ($categories as $c): ?><option <?= $cat === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select>
    <button class="btn-ghost">Ara</button>
</form>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Kod</th><th>Ürün</th><th>Birim</th><th class="num">Satış (KDV hariç)</th><th class="num">KDV</th>
        <?php foreach ($warehouses as $w): ?><th class="num"><?= e($w['code']) ?></th><?php endforeach; ?><th class="num">Toplam</th></tr></thead>
    <tbody>
    <?php foreach ($products->items as $p): $lv = $levels[$p['id']] ?? []; $tot = array_sum($lv); ?>
        <tr><td class="font-mono text-xs"><?= e($p['code']) ?></td>
            <td><?php if (can('stock.view')): ?><a class="hover:underline" href="<?= e(route('products.show', $p)) ?>"><?= e($p['name']) ?></a><?php else: ?><?= e($p['name']) ?><?php endif; ?>
                <?php if ($p['critical_stock'] !== null && $tot <= (int) $p['critical_stock']): ?><span class="badge bg-red-100 text-red-800">kritik</span><?php endif; ?>
                <?php if ($p['sale_price'] === null): ?><span class="badge bg-amber-100 text-amber-800">fiyatsız</span><?php endif; ?></td>
            <td><?= e($p['unit']) ?></td><td class="num"><?= e(Fmt::tl($p['sale_price'] === null ? null : (int) $p['sale_price'])) ?></td><td class="num">%<?= e($p['vat_rate']) ?></td>
            <?php foreach ($warehouses as $w): ?><td class="num"><?= e(Fmt::qty((int) ($lv[$w['id']] ?? 0))) ?></td><?php endforeach; ?>
            <td class="num font-medium"><?= e(Fmt::qty($tot)) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?= $products->links() ?>
