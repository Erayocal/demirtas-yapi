<?php $title = 'Parolamı değiştir'; ?>
<form method="POST" action="<?= e(route('password.update')) ?>" class="card card-b grid gap-4 max-w-md"><?= csrf_field() ?>
    <div><label class="label">Mevcut parola</label><input name="current" type="password" class="input" required autocomplete="current-password"></div>
    <div><label class="label">Yeni parola</label><input name="password" type="password" class="input" required minlength="10" autocomplete="new-password"><p class="text-xs text-stone-500 mt-1">En az 10 karakter, harf ve rakam. Değişince mobil uygulamadan yeniden giriş gerekir.</p></div>
    <div><label class="label">Yeni parola (tekrar)</label><input name="password_confirmation" type="password" class="input" required autocomplete="new-password"></div>
    <div><button class="btn-primary">Değiştir</button></div>
</form>
