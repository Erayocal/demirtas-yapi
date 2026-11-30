<?php $layout = null; ?>
<!DOCTYPE html>
<html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= e($heading) ?></title>
<link rel="stylesheet" href="<?= e(asset('assets/app.css')) ?>"></head>
<body class="min-h-screen grid place-items-center bg-stone-100 text-stone-900">
<div class="card card-b max-w-md text-center space-y-3">
    <div class="text-5xl font-bold text-brand-700"><?= e($status) ?></div>
    <h1 class="text-xl font-semibold"><?= e($heading) ?></h1>
    <p class="text-stone-600"><?= e($message) ?></p>
    <a href="/baslangic" class="btn-primary inline-block">Ana sayfaya dön</a>
</div></body></html>
