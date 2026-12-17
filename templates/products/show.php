<?php
$title = $product['code'] . ' · ' . $product['name'];
if (can('products.manage')) { ob_start(); ?><a class="btn-ghost" href="<?= e(route('products.edit', $product)) ?>">Düzenle</a><?php $actions = ob_get_clean(); }
$typeLabels = ['opening' => 'Açılış', 'sale' => 'Satış (irsaliye)', 'transfer_in' => 'Transfer giriş', 'transfer_out' => 'Transfer çıkış', 'count_adjustment' => 'Sayım farkı', 'purchase' => 'Alış', 'return' => 'İade'];
$num = fn ($v) => $v === null ? null : (int) $v;
?>
<div class="grid lg:grid-cols-3 gap-6 mb-6">
    <div class="card">
        <div class="card-h">Stok <?= e($at ? '(' . Fmt::date($at) . ' gün sonu)' : '(güncel)') ?></div>
        <div class="card-b">
            <?php foreach ($warehouses as $w): ?><div class="flex justify-between py-1.5 border-b border-stone-100"><span><?= e($w['name']) ?></span><span class="tabular-nums font-medium"><?= e(Fmt::qty($levels[$w['id']])) ?> <?= e($product['unit']) ?></span></div><?php endforeach; ?>
            <div class="flex justify-between pt-2 font-semibold"><span>Toplam</span><span class="tabular-nums"><?= e(Fmt::qty(array_sum($levels))) ?> <?= e($product['unit']) ?></span></div>
            <form class="mt-4 flex gap-2"><input type="date" name="tarih" value="<?= e($at) ?>" class="input"><button class="btn-ghost">Geçmiş tarih</button></form>
            <p class="text-xs text-stone-500 mt-2">Stok saklanmaz; seçilen tarihe kadarki hareketlerin toplamıdır.</p>
        </div>
    </div>
    <div class="card"><div class="card-h">Ürün bilgisi</div><dl class="card-b text-sm space-y-1.5">
        <div class="flex justify-between"><dt class="text-stone-500">Kategori</dt><dd><?= e($product['category']) ?></dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Temel birim</dt><dd><?= e($product['unit']) ?></dd></div>
        <?php foreach ($units as $unit => [$fnum, $fden]): ?><div class="flex justify-between"><dt class="text-stone-500">Ek birim</dt><dd>1 <?= e($unit) ?> = <?= e(rtrim(rtrim(number_format($fnum / $fden, 4, ',', ''), '0'), ',')) ?> <?= e($product['unit']) ?></dd></div><?php endforeach; ?>
        <div class="flex justify-between"><dt class="text-stone-500">Alış / Satış</dt><dd><?= e(Fmt::tl($num($product['cost_price']))) ?> / <?= e(Fmt::tl($num($product['sale_price']))) ?></dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">KDV</dt><dd>%<?= e($product['vat_rate']) ?></dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Kritik stok</dt><dd><?= e(Fmt::qty($num($product['critical_stock']))) ?></dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Barkod</dt><dd class="font-mono"><?= e($product['barcode'] ?? '—') ?></dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Tedarikçi</dt><dd><?= e($supplier['name'] ?? '—') ?></dd></div>
    </dl></div>
    <?php if (can('stock.move')): ?>
    <div class="space-y-4">
        <form method="POST" action="<?= e(route('products.receive', $product)) ?>" class="card card-b space-y-2"><?= csrf_field() ?>
            <div class="font-semibold">Mal kabul <span class="text-xs font-normal text-stone-500">(tedarikçiden gelen ürün)</span></div>
            <div class="grid grid-cols-2 gap-2">
                <select name="warehouse_id" class="input"><?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['code']) ?></option><?php endforeach; ?></select>
                <input name="document_no" class="input" placeholder="İrsaliye / fatura no" required maxlength="50">
                <input name="qty" class="input" placeholder="Miktar" inputmode="decimal" required>
                <select name="unit" class="input"><?php foreach (array_merge([$product['unit']], array_keys($units)) as $u): ?><option><?= e($u) ?></option><?php endforeach; ?></select>
                <input name="unit_cost" class="input col-span-2" placeholder="Birim alış fiyatı (isteğe bağlı, maliyeti günceller)" inputmode="decimal">
            </div>
            <button class="btn-ok">Stoka al</button>
        </form>
        <form method="POST" action="<?= e(route('products.transfer', $product)) ?>" class="card card-b space-y-2"><?= csrf_field() ?>
            <div class="font-semibold">Depolar arası transfer</div>
            <div class="grid grid-cols-2 gap-2">
                <select name="from" class="input"><?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['code']) ?>'dan</option><?php endforeach; ?></select>
                <select name="to" class="input"><?php foreach (array_reverse($warehouses) as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['code']) ?>'a</option><?php endforeach; ?></select>
                <input name="qty" class="input" placeholder="Miktar" inputmode="decimal" required>
                <select name="unit" class="input"><?php foreach (array_merge([$product['unit']], array_keys($units)) as $u): ?><option><?= e($u) ?></option><?php endforeach; ?></select>
            </div>
            <button class="btn-primary">Transfer et</button>
        </form>
        <form method="POST" action="<?= e(route('products.count', $product)) ?>" class="card card-b space-y-2"><?= csrf_field() ?>
            <div class="font-semibold">Sayım girişi <span class="text-xs font-normal text-stone-500">(<?= e($product['unit']) ?>)</span></div>
            <div class="grid grid-cols-2 gap-2">
                <select name="warehouse_id" class="input"><?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['code']) ?></option><?php endforeach; ?></select>
                <input name="qty" class="input" placeholder="Sayılan" inputmode="decimal" required>
            </div>
            <button class="btn-ghost">Farkı kaydet</button>
        </form>
    </div>
    <?php endif; ?>
</div>
<div class="card overflow-x-auto"><div class="card-h">Stok hareketleri</div><table class="tbl">
    <thead><tr><th>Tarih</th><th>Depo</th><th>Hareket</th><th>Belge / not</th><th class="num">Miktar (<?= e($product['unit']) ?>)</th></tr></thead>
    <tbody><?php foreach ($movements->items as $m): $q = (int) $m['qty']; ?>
        <tr><td><?= e(Fmt::datetime($m['moved_at'])) ?></td><td><?= e($m['warehouse_code']) ?></td><td><?= e($typeLabels[$m['type']] ?? $m['type']) ?></td><td><?= e($m['note']) ?></td>
            <td class="num <?= $q < 0 ? 'text-red-700' : 'text-emerald-700' ?>"><?= $q > 0 ? '+' : '' ?><?= e(Fmt::qty($q)) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
<?= $movements->links() ?>
