<?php
$title = 'Alış faturası gir (TL)';
$unitsBy = [];
foreach ($units as $u) $unitsBy[$u['product_id']][] = $u['unit'];
$rows = old('lines', array_fill(0, 6, []));
?>
<form method="POST" action="<?= e(route('purchases.store')) ?>" class="card" data-confirm="Alış faturası işlenecek. Devam?"><?= csrf_field() ?>
    <div class="card-b grid md:grid-cols-4 gap-4">
        <div class="md:col-span-2"><label class="label">Tedarikçi</label><select name="account_id" class="input" required><option value="">Seçin</option>
            <?php foreach ($suppliers as $s): ?><option value="<?= e($s['id']) ?>" <?= (string) old('account_id', $selected) === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['code'] . ' · ' . $s['name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="label">Tedarikçinin fatura no</label><input name="document_no" class="input" required maxlength="50" value="<?= e(old('document_no')) ?>"></div>
        <div><label class="label">Fatura tarihi</label><input type="date" name="date" class="input" required max="<?= e(date('Y-m-d')) ?>" value="<?= e(old('date', date('Y-m-d'))) ?>"></div>
        <div class="md:col-span-2"><label class="label">Mal hangi depoya girsin?</label><select name="warehouse_id" class="input">
            <?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['name']) ?></option><?php endforeach; ?>
            <option value="">Stoğa alma (mal daha önce "Mal kabul" ile alındı)</option></select></div>
        <div class="md:col-span-2"><label class="label">Genel iskonto (isteğe bağlı)</label><div class="flex gap-2"><select name="general_discount_type" class="input w-auto"><option value="pct">%</option><option value="amount">TL</option></select>
            <input name="general_discount_value" class="input" inputmode="decimal" value="<?= e(old('general_discount_value')) ?>"></div></div>
    </div>
    <datalist id="urunler"><?php foreach ($products as $p): ?><option value="<?= e($p['code'] . ' · ' . $p['name']) ?>"><?php endforeach; ?></datalist>
    <div class="overflow-x-auto"><table class="tbl">
        <thead><tr><th>Ürün (kod veya ad yazıp seçin)</th><th>Birim</th><th class="num">Miktar</th><th class="num">Birim fiyat (KDV hariç)</th><th class="num">İsk. %</th></tr></thead>
        <tbody><?php foreach ($rows as $i => $row): ?>
            <tr><td><input name="lines[<?= $i ?>][product]" list="urunler" class="input min-w-72" value="<?= e($row['product'] ?? '') ?>"></td>
                <td><input name="lines[<?= $i ?>][unit]" class="input w-24" placeholder="TORBA" value="<?= e($row['unit'] ?? '') ?>"></td>
                <td><input name="lines[<?= $i ?>][qty]" class="input text-right w-28" inputmode="decimal" value="<?= e($row['qty'] ?? '') ?>"></td>
                <td><input name="lines[<?= $i ?>][unit_price]" class="input text-right w-32" inputmode="decimal" value="<?= e($row['unit_price'] ?? '') ?>"></td>
                <td><input name="lines[<?= $i ?>][discount_pct]" class="input text-right w-20" inputmode="decimal" value="<?= e($row['discount_pct'] ?? '') ?>"></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <div class="card-b border-t border-stone-200 flex flex-wrap items-center justify-between gap-3">
        <p class="text-xs text-stone-500 max-w-2xl">Birim boş bırakılırsa ürünün temel birimi kullanılır. KDV ürün kartındaki orandan hesaplanır. Fatura tedarikçiyi KDV dahil toplam kadar alacaklandırır; ürünün maliyeti iskontolu alış fiyatına güncellenir.</p>
        <button class="btn-primary">Faturayı işle</button>
    </div>
</form>
