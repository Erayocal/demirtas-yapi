<?php $layout = null; $errors = \App\Core\Session::flashed('_errors', []); ?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
    <title>Parolamı unuttum · Demirtaş Yapı Market</title>
    <link rel="stylesheet" href="<?= e(asset('assets/app.css')) ?>">
</head>
<body class="min-h-screen bg-stone-900 flex items-center justify-center p-4">
<form method="POST" action="/parolami-unuttum" class="card w-full max-w-sm p-6 space-y-4">
    <?= csrf_field() ?>
    <div><div class="text-lg font-bold">Parolamı unuttum</div><div class="text-sm text-stone-500">Kayıtlı e-postanıza sıfırlama bağlantısı gönderilir.</div></div>
    <?php if ($m = \App\Core\Session::flashed('ok')): ?><div class="rounded-lg bg-emerald-50 border border-emerald-200 px-3 py-2 text-sm text-emerald-800"><?= e($m) ?></div><?php endif; ?>
    <?php if ($m = \App\Core\Session::flashed('error')): ?><div class="rounded-lg bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-900"><?= e($m) ?></div><?php endif; ?>
    <?php foreach ($errors as $err): ?><div class="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($mailReady): ?>
        <div><label class="label" for="email">E-posta</label><input class="input" id="email" name="email" type="email" required autofocus autocomplete="username"></div>
        <button class="btn-primary w-full justify-center">Bağlantı gönder</button>
    <?php else: ?>
        <div class="rounded-lg bg-stone-100 px-3 py-2 text-sm text-stone-700">Bu kurulumda e-posta gönderimi henüz yapılandırılmamış. Parolanızı yöneticiniz (patron) <b>Kullanıcılar</b> ekranından yenileyebilir.</div>
    <?php endif; ?>
    <div class="text-center"><a class="text-sm text-stone-500 hover:underline" href="/login">Girişe dön</a></div>
</form>
</body>
</html>
