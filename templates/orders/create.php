<?php $title = 'Yeni Sipariş'; ?>
<script type="application/json" id="order-data"><?= json_encode(['products' => $products, 'canSetPrice' => $canSetPrice], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<form method="POST" action="<?= e(route('orders.store')) ?>" id="order-form" class="space-y-4">
    <?= csrf_field() ?>
    <!-- Formun her açılışında üretilen tekil anahtar: çift tıklama / yeniden gönderimde ikinci sipariş oluşmaz -->
    <input type="hidden" name="client_uuid" id="client_uuid" value="<?= e(old('client_uuid', uuid4())) ?>">
    <div class="card card-b grid md:grid-cols-3 gap-4">
        <div class="md:col-span-2"><label class="label">Müşteri</label>
            <select name="account_id" class="input" required><option value="">Seçin…</option>
                <?php foreach ($accounts as $a): ?><option value="<?= e($a['id']) ?>" <?= (string) old('account_id', $selected) === (string) $a['id'] ? 'selected' : '' ?>><?= e($a['code']) ?> · <?= e($a['name']) ?></option><?php endforeach; ?></select></div>
        <div><label class="label">Sevk deposu</label><select name="warehouse_id" class="input"><?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['name']) ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="card overflow-x-auto">
        <div class="card-h">Satırlar <button type="button" class="btn-ghost py-1" data-add-line>+ Satır ekle</button></div>
        <datalist id="product-list"><?php foreach ($products as $p): ?><option value="<?= e($p['code']) ?> · <?= e($p['name']) ?>"></option><?php endforeach; ?></datalist>
        <table class="tbl"><thead><tr><th class="w-2/5">Ürün</th><th>Birim</th><th class="num">Miktar</th><th class="num">Birim fiyat</th><th class="num">İsk. %</th><th class="num">KDV</th><th class="num">Net</th><th></th></tr></thead>
            <tbody id="lines"></tbody></table>
    </div>
    <div class="grid md:grid-cols-2 gap-4">
        <div class="card card-b space-y-3">
            <div><label class="label">Genel (fatura altı) iskonto</label>
                <div class="flex gap-2"><select name="general_discount_type" class="input w-auto" data-recalc><option value="pct">%</option><option value="amount">TL</option></select>
                    <input name="general_discount_value" class="input" inputmode="decimal" value="<?= e(old('general_discount_value', 0)) ?>" data-recalc></div>
                    <?php $lim = \App\Services\SalesService::discountLimitBp(\App\Core\Auth::role() ?? ''); ?>
                    <p class="text-xs text-stone-500 mt-1">İskonto %100 olamaz.<?= $lim !== null ? ' Liste fiyatına göre toplam indirim %' . e(rtrim(rtrim(number_format($lim / 100, 2, ',', ''), '0'), ',')) . "'u aşarsa veya satış maliyetin altına inerse sipariş patron onayına düşer." : '' ?></p></div>
            <div><label class="label">Not</label><textarea name="note" class="input" rows="2"><?= e(old('note')) ?></textarea></div>
        </div>
        <div class="card card-b text-sm space-y-1.5" id="summary"></div>
    </div>
    <div class="flex items-center gap-3"><button class="btn-primary">Siparişi kaydet</button>
        <span class="text-xs text-stone-500">Ön izleme tutarları bilgi amaçlıdır; kesin hesap sunucuda yapılır. Risk limiti aşılırsa sipariş patron onayına düşer.</span></div>
</form>
