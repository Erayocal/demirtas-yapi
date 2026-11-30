<?php $title = 'Kritik Stok Uyarıları'; ?>
<p class="text-sm text-stone-600 mb-4">İki depo toplam stoğu kritik seviyenin altına düşmüş veya eşit ürünler (en acil en üstte).</p>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Kod</th><th>Ürün</th><th class="num">Toplam stok</th><th class="num">Kritik seviye</th><th class="num">Eksik</th><th>Tedarikçi</th></tr></thead>
    <tbody><?php foreach ($products as $p): ?>
        <tr><td class="font-mono text-xs"><?= e($p['code']) ?></td><td><a class="hover:underline" href="<?= e(route('products.show', $p)) ?>"><?= e($p['name']) ?></a></td>
            <td class="num text-red-700"><?= e(Fmt::qty((int) $p['total_stock'])) ?> <?= e($p['unit']) ?></td><td class="num"><?= e(Fmt::qty((int) $p['critical_stock'])) ?></td>
            <td class="num"><?= e(Fmt::qty((int) $p['critical_stock'] - (int) $p['total_stock'])) ?></td><td><?= e($p['supplier_name']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$products): ?><tr><td colspan="6" class="text-stone-500">Kritik seviyede ürün yok.</td></tr><?php endif; ?></tbody></table></div>
