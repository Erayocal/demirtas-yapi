<?php
$exists = isset($u['id']);
$title = $exists ? 'Kullanıcı düzenle' : 'Yeni kullanıcı';
$v = fn (string $k, $default = '') => old($k, $u[$k] ?? $default);
$hasOld = (bool) \App\Core\Session::flashed('_old');
?>
<form method="POST" action="<?= e($exists ? route('users.update', $u) : route('users.store')) ?>" class="card card-b grid md:grid-cols-2 gap-4 max-w-3xl" autocomplete="off">
    <?= csrf_field() ?>
    <div><label class="label">Ad soyad</label><input name="name" class="input" required maxlength="255" value="<?= e($v('name')) ?>"></div>
    <div><label class="label">E-posta (giriş adı)</label><input name="email" type="email" class="input" required value="<?= e($v('email')) ?>"></div>
    <div><label class="label">Rol</label><select name="role" class="input"><?php foreach (\App\Support\Permissions::ROLES as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('role') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div><label class="label"><?= $exists ? 'Yeni parola (boş bırakılırsa değişmez)' : 'Parola' ?></label><input name="password" type="password" class="input" autocomplete="new-password" <?= $exists ? '' : 'required' ?> minlength="10"><p class="text-xs text-stone-500 mt-1">En az 10 karakter, harf ve rakam.</p></div>
    <?php if ($exists): ?><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_active" value="1" <?= ($hasOld ? old('is_active', false) : $u['is_active']) ? 'checked' : '' ?>> Aktif</label><?php endif; ?>
    <div class="md:col-span-2"><button class="btn-primary">Kaydet</button></div>
</form>
