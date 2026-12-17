<?php $layout = null; $errors = \App\Core\Session::flashed('_errors', []); ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
    <title>Yeni parola · Demirtaş Yapı Market</title>
    <link rel="stylesheet" href="<?= e(asset('assets/app.css')) ?>">
</head>
<body class="min-h-screen bg-stone-900 flex items-center justify-center p-4">
<form method="POST" action="/parola-sifirla" class="card w-full max-w-sm p-6 space-y-4">
    <?= csrf_field() ?>
    <div class="text-lg font-bold">Yeni parola belirle</div>
    <?php if ($m = \App\Core\Session::flashed('ok')): ?><div class="rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-2 text-sm text-emerald-800"><?= e($m) ?></div><?php endif; ?>
    <?php if ($m = \App\Core\Session::flashed('error')): ?><div class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-900"><?= e($m) ?></div><?php endif; ?>
    <?php foreach ($errors as $err): ?><div class="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($token): ?>
        <input type="hidden" name="t" value="<?= e($token) ?>">
        <div><label class="label" for="password">Yeni parola</label><input class="input" id="password" name="password" type="password" required minlength="10" autocomplete="new-password"><p class="text-xs text-stone-500 mt-1">En az 10 karakter, harf ve rakam.</p></div>
        <div><label class="label" for="password_confirmation">Yeni parola (tekrar)</label><input class="input" id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"></div>
        <button class="btn-primary w-full justify-center">Parolayı değiştir</button>
    <?php else: ?>
        <div class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-900">Bağlantı geçersiz, kullanılmış veya süresi dolmuş.</div>
        <a class="btn-primary w-full justify-center" href="/parolami-unuttum">Yeni bağlantı iste</a>
    <?php endif; ?>
</form>
</body>
</html>
