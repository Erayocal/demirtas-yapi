<?php $title = 'Tahsilat Gir'; ?>
<form method="POST" action="<?= e(route('payments.store')) ?>" class="card card-b grid md:grid-cols-2 gap-4 max-w-3xl"><?= csrf_field() ?>
    <div class="md:col-span-2"><label class="label">Müşteri</label><select name="account_id" class="input" required><option value="">Seçin…</option>
        <?php foreach ($accounts as $a): ?><option value="<?= e($a['id']) ?>" <?= (string) old('account_id', $selected) === (string) $a['id'] ? 'selected' : '' ?>><?= e($a['code']) ?> · <?= e($a['name']) ?></option><?php endforeach; ?></select></div>
    <div><label class="label">Ödeme türü</label><select name="method" class="input"><?php foreach (\App\Models\Payment::METHODS as $k => $v): ?><option value="<?= e($k) ?>" <?= old('method') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
    <div><label class="label">Tutar (TL)</label><input name="amount" class="input" inputmode="decimal" required value="<?= e(old('amount')) ?>"></div>
    <div><label class="label">Tarih</label><input type="date" name="date" class="input" value="<?= e(old('date', date('Y-m-d'))) ?>" required></div>
    <div><label class="label">Açıklama</label><input name="description" class="input" value="<?= e(old('description')) ?>"></div>
    <fieldset class="md:col-span-2 grid md:grid-cols-3 gap-4 border-t pt-4"><legend class="text-sm font-semibold pr-2">Çek bilgileri (yalnızca çekte)</legend>
        <div><label class="label">Çek vadesi</label><input type="date" name="cheque_due_date" class="input" value="<?= e(old('cheque_due_date')) ?>"></div>
        <div><label class="label">Banka</label><input name="cheque_bank" class="input" value="<?= e(old('cheque_bank')) ?>"></div>
        <div><label class="label">Çek no</label><input name="cheque_number" class="input" value="<?= e(old('cheque_number')) ?>"></div>
    </fieldset>
    <div class="md:col-span-2"><button class="btn-primary">Tahsilatı kaydet</button></div>
</form>
