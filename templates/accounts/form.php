<?php
$exists = isset($account['id']);
$title = $exists ? 'Cari düzenle' : 'Yeni cari';
$v = fn (string $k, $default = '') => old($k, $account[$k] ?? $default);
$hasOld = (bool) \App\Core\Session::flashed('_old');
?>
<form method="POST" action="<?= e($exists ? route('accounts.update', $account) : route('accounts.store')) ?>" class="card card-b grid md:grid-cols-3 gap-4 max-w-5xl">
    <?= csrf_field() ?>
    <div><label class="label">Cari kodu</label><input name="code" class="input" required value="<?= e($v('code')) ?>" placeholder="120.01.xxx"></div>
    <div><label class="label">Tip</label><select name="type" class="input"><option value="customer" <?= $v('type') === 'customer' ? 'selected' : '' ?>>Müşteri</option><option value="supplier" <?= $v('type') === 'supplier' ? 'selected' : '' ?>>Tedarikçi</option></select></div>
    <div><label class="label">Döviz</label><select name="currency" class="input"><?php foreach (['TRY', 'EUR'] as $c): ?><option <?= $v('currency', 'TRY') === $c ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></div>
    <div class="md:col-span-2"><label class="label">Ünvan</label><input name="name" class="input" required value="<?= e($v('name')) ?>"></div>
    <div><label class="label">VKN / TCKN</label><input name="tax_id" class="input" value="<?= e($v('tax_id')) ?>" inputmode="numeric"></div>
    <div><label class="label">Vergi dairesi</label><input name="tax_office" class="input" value="<?= e($v('tax_office')) ?>"></div>
    <div><label class="label">Telefon</label><input name="phone" class="input" value="<?= e($v('phone')) ?>"></div>
    <div><label class="label">E-posta</label><input name="email" type="email" class="input" value="<?= e($v('email')) ?>"></div>
    <div><label class="label">İl</label><input name="city" class="input" value="<?= e($v('city')) ?>"></div>
    <div><label class="label">İlçe</label><input name="district" class="input" value="<?= e($v('district')) ?>"></div>
    <div><label class="label">Satışçı</label><select name="salesperson_id" class="input"><option value="">—</option><?php foreach ($salespeople as $s): ?><option value="<?= e($s['id']) ?>" <?= (string) $v('salesperson_id') === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
    <div><label class="label">Risk limiti (TL)</label><input name="risk_limit" class="input" value="<?= e(old('risk_limit', isset($account['risk_limit']) && $account['risk_limit'] !== null ? (int) $account['risk_limit'] / 100 : '')) ?>" inputmode="decimal"></div>
    <div><label class="label">Vade (gün)</label><input name="payment_term_days" type="number" min="0" class="input" value="<?= e($v('payment_term_days', 30)) ?>"></div>
    <div class="flex flex-wrap gap-4 items-end text-sm md:col-span-3">
        <?php foreach (['risk_unlimited' => 'Limitsiz risk', 'cash_only' => 'Peşin çalış', 'sales_blocked' => 'Satışa bloke', 'is_active' => 'Aktif'] as $f => $l): ?>
            <?php $checked = $hasOld ? (bool) old($f, false) : (bool) ($account[$f] ?? ($f === 'is_active')); ?>
            <label class="flex items-center gap-2"><input type="checkbox" name="<?= $f ?>" value="1" <?= $checked ? 'checked' : '' ?>> <?= e($l) ?></label>
        <?php endforeach; ?>
    </div>
    <div class="md:col-span-3"><label class="label">Not</label><textarea name="note" class="input" rows="2"><?= e($v('note')) ?></textarea></div>
    <div class="md:col-span-3"><button class="btn-primary">Kaydet</button></div>
</form>
