<?php
$exists = isset($product['id']);
$title = $exists ? 'Ürün düzenle · ' . $product['code'] : 'Yeni ürün';
$v = fn (string $k, $default = '') => old($k, $product[$k] ?? $default);
$tl = fn ($k) => old($k, isset($product[$k]) && $product[$k] !== null ? number_format((int) $product[$k] / 100, 2, ',', '') : '');
$hasOld = (bool) \App\Core\Session::flashed('_old');
$unitRows = [];
foreach ($units as $u => [$n, $d]) $unitRows[] = ['unit' => $u, 'factor' => $d === 1 ? (string) $n : "$n/$d"];
$unitRows = old('units', $unitRows);
while (count($unitRows) < count($units) + 2) $unitRows[] = ['unit' => '', 'factor' => ''];
?>
<form method="POST" action="<?= e($exists ? route('products.update', $product) : route('products.store')) ?>" class="card card-b grid md:grid-cols-3 gap-4 max-w-5xl">
    <?= csrf_field() ?>
    <div><label class="label">Ürün kodu</label><input name="code" class="input" required maxlength="20" value="<?= e($v('code')) ?>" placeholder="CMN-0001"></div>
    <div class="md:col-span-2"><label class="label">Ürün adı</label><input name="name" class="input" required maxlength="255" value="<?= e($v('name')) ?>"></div>
    <div><label class="label">Kategori</label><input name="category" class="input" required list="kategoriler" value="<?= e($v('category')) ?>"><datalist id="kategoriler"><?php foreach ($categories as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist></div>
    <div><label class="label">Temel birim (stok bu birimde tutulur)</label><input name="unit" class="input" required maxlength="10" list="birimler" value="<?= e($v('unit')) ?>"><datalist id="birimler"><?php foreach (['ADET', 'TORBA', 'KG', 'TON', 'M', 'M2', 'KOVA', 'KUTU', 'PAKET', 'RULO', 'MAKARA', 'BOY'] as $u): ?><option value="<?= $u ?>"><?php endforeach; ?></datalist></div>
    <div><label class="label">KDV</label><select name="vat_rate" class="input"><?php foreach ([20, 10, 1, 0] as $k): ?><option value="<?= $k ?>" <?= (string) $v('vat_rate') === (string) $k ? 'selected' : '' ?>>%<?= $k ?></option><?php endforeach; ?></select></div>
    <div><label class="label">Satış fiyatı (KDV hariç, temel birim başına)</label><input name="sale_price" class="input" required inputmode="decimal" value="<?= e($tl('sale_price')) ?>"></div>
    <div><label class="label">Alış fiyatı / maliyet</label><input name="cost_price" class="input" inputmode="decimal" value="<?= e($tl('cost_price')) ?>"></div>
    <div><label class="label">Kritik stok (temel birim)</label><input name="critical_stock" class="input" inputmode="decimal" value="<?= e(old('critical_stock', isset($product['critical_stock']) && $product['critical_stock'] !== null ? \App\Domain\Support\Quantity::fromMilli((int) $product['critical_stock']) : '')) ?>"></div>
    <div><label class="label">Barkod</label><input name="barcode" class="input" inputmode="numeric" maxlength="14" value="<?= e($v('barcode')) ?>"></div>
    <div class="md:col-span-2"><label class="label">Tedarikçi</label><select name="supplier_account_id" class="input"><option value="">—</option><?php foreach ($suppliers as $s): ?><option value="<?= e($s['id']) ?>" <?= (string) $v('supplier_account_id') === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['code'] . ' · ' . $s['name']) ?></option><?php endforeach; ?></select></div>
    <div class="md:col-span-3">
        <div class="label">Ek birimler <span class="font-normal text-stone-500">(1 ek birim = kaç temel birim; ör. TON → 1000, torba ürününde KG → 1/50)</span></div>
        
        <div class="grid sm:grid-cols-4 gap-2">
        <?php foreach ($unitRows as $i => $row): $locked = in_array($row['unit'], $usedUnits, true); ?>
            <div class="flex gap-1"><input name="units[<?= $i ?>][unit]" class="input" placeholder="Birim" value="<?= e($row['unit']) ?>" <?= $locked ? 'readonly' : '' ?>><input name="units[<?= $i ?>][factor]" class="input" placeholder="Katsayı" value="<?= e($row['factor']) ?>" <?= $locked ? 'readonly title="Siparişlerde kullanıldı, değiştirilemez"' : '' ?>></div>
            
        <?php endforeach; ?>
        </div>
    </div>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" <?= ($hasOld ? old('is_active', false) : ($product['is_active'] ?? 1)) ? 'checked' : '' ?>> Satışta (aktif)</label>
    <div class="md:col-span-3"><button class="btn-primary">Kaydet</button></div>
</form>
