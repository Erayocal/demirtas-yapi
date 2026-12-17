<?php
use App\Core\Auth;
use App\Core\Session;
use App\Support\Permissions;
$user = Auth::user();
$errors = Session::flashed('_errors', []);
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title ?? 'Demirtaş') ?> · Demirtaş Yapı Market</title>
    <link rel="stylesheet" href="<?= e(asset('assets/app.css')) ?>">
    <script src="<?= e(asset('assets/app.js')) ?>" defer></script>
</head>
<body class="bg-stone-100 text-ink antialiased">
<div class="min-h-screen lg:flex">
    <aside class="lg:w-60 bg-stone-900 text-white lg:min-h-screen shrink-0">
        <div class="px-5 py-4 border-b border-stone-800">
            <div class="font-bold tracking-tight">Demirtaş <span class="text-brand-100/80">Yapı</span></div>
            <div class="text-xs text-stone-400"><?= e($user['name']) ?> · <?= e(Permissions::ROLES[$user['role']]) ?></div>
        </div>
        <nav class="p-3 space-y-0.5">
            <?php $nav = [
                ['dashboard', 'dashboard.view', 'Patron Paneli'],
                ['assistant.index', 'assistant.use', 'Yapay Zekâ Asistanı'],
                ['orders.approvals', 'orders.approve', 'Onay Bekleyenler'],
                ['orders.index', 'orders.view', 'Siparişler'],
                ['orders.create', 'orders.create', 'Yeni Sipariş'],
                ['invoices.index', 'invoices.view', 'Faturalar'],
                ['accounts.index', 'accounts.view', 'Cariler'],
                ['reports.aging', 'reports.aging', 'Yaşlandırma'],
                ['payments.create', 'payments.manage', 'Tahsilat Gir'],
                ['cheques.index', 'payments.manage', 'Çek Portföyü'],
                ['purchases.index', 'purchases.manage', 'Alış Faturaları'],
                ['fx.rates', 'rates.view', 'Döviz & TCMB Kurları'],
                ['products.index', 'products.view', 'Ürünler & Stok'],
                ['stock.critical', 'stock.view', 'Kritik Stok'],
                ['import.index', 'import.run', 'Aktarım Raporu'],
                ['landing.requests', 'dashboard.view', 'Kalfa Demo Talepleri'],
                ['audit.index', 'audit.view', 'İşlem Kaydı'],
                ['users.index', 'users.manage', 'Kullanıcılar'],
                ['backup', 'backup.download', 'Veri Yedeği'],
            ]; ?>
            <?php foreach ($nav as [$route, $ability, $label]): ?>
                <?php if (can($ability)): ?>
                    <a href="<?= e(route($route)) ?>" class="nav-a <?= is_active($route) ? 'active' : '' ?>"><?= e($label) ?></a>
                <?php endif; ?>
            <?php endforeach; ?>
            <a href="<?= e(route('password.edit')) ?>" class="nav-a <?= is_active('password.edit') ? 'active' : '' ?>">Parolamı değiştir</a>
            <form method="POST" action="<?= e(route('logout')) ?>" class="pt-3"><?= csrf_field() ?>
                <button class="nav-a w-full">Çıkış</button>
            </form>
        </nav>
    </aside>
    <main class="flex-1 min-w-0 p-4 lg:p-8">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <h1 class="text-xl font-semibold"><?= e($title ?? '') ?></h1>
            <div class="flex flex-wrap gap-2"><?= $actions ?? '' ?></div>
        </div>
        <?php if (flash('ok')): ?><div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-800"><?= e(flash('ok')) ?></div><?php endif; ?>
        <?php if (flash('error')): ?><div class="mb-4 rounded-lg bg-amber-50 border border-amber-300 px-4 py-3 text-sm text-amber-900"><?= e(flash('error')) ?></div><?php endif; ?>
        <?php if ($errors): ?>
            <div class="mb-4 rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800">
                <ul class="list-disc pl-5"><?php foreach ($errors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <?= $content ?>
    </main>
</div>
</body>
</html>
