<?php $layout = null; $errors = \App\Core\Session::flashed('_errors', []); ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Giriş · Demirtaş Yapı Market</title>
    <link rel="stylesheet" href="<?= e(asset('assets/app.css')) ?>">
</head>
<body class="min-h-screen bg-stone-900 flex items-center justify-center p-4">
<form method="POST" action="/login" class="card w-full max-w-sm p-6 space-y-4">
    <?= csrf_field() ?>
    <div>
        <div class="text-lg font-bold">Demirtaş Yapı Market</div>
        <div class="text-sm text-stone-500">Ön muhasebe, stok ve saha satış</div>
    </div>
    <?php if ($m = \App\Core\Session::flashed('ok')): ?><div class="rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-2 text-sm text-emerald-800"><?= e($m) ?></div><?php endif; ?>
    <?php if ($m = \App\Core\Session::flashed('error')): ?><div class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-900"><?= e($m) ?></div><?php endif; ?>
    <?php if ($errors): ?><div class="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800"><?= e(reset($errors)) ?></div><?php endif; ?>
    <div><label class="label" for="email">E-posta</label><input class="input" id="email" name="email" type="email" value="<?= e(old('email')) ?>" required autofocus autocomplete="username"></div>
    <div><label class="label" for="password">Parola</label><input class="input" id="password" name="password" type="password" required autocomplete="current-password"></div>
    <button class="btn-primary w-full justify-center">Giriş yap</button>
    <div class="text-center"><a class="text-sm text-stone-500 hover:underline" href="/parolami-unuttum">Parolamı unuttum</a></div>
</form>
</body>
</html>
