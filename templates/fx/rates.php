<?php $title = 'Döviz & TCMB Kurları'; $trim = fn ($v) => rtrim(rtrim((string) $v, '0'), '.'); ?>
<?php ob_start(); ?><form method="POST" action="<?= e(route('fx.rates')) ?>"><?= csrf_field() ?><button class="btn-primary">Bugünün kurunu TCMB'den çek</button></form><?php $actions = ob_get_clean(); ?>
<p class="text-sm text-stone-600 mb-4">Kaynak: TCMB günlük kurları (tcmb.gov.tr/kurlar). Kurlar ilk ihtiyaç anında otomatik çekilir ve saklanır; hafta sonu/tatilde bir önceki iş gününün kuru kullanılır.
    İşlemlerde kullanılan kur: <b>döviz <?= $type === 'selling' ? 'satış' : 'alış' ?></b>.</p>
<div class="grid lg:grid-cols-2 gap-6">
    <div class="card"><div class="card-h">Dövizli cariler</div><table class="tbl"><tbody>
        <?php foreach ($fxAccounts as $a): ?><tr><td><a class="hover:underline" href="<?= e(route('accounts.show', $a)) ?>"><?= e($a['code']) ?> · <?= e($a['name']) ?></a></td><td><?= e($a['currency']) ?></td>
            <td class="num"><?= e(Fmt::tl(abs(\App\Models\Account::fxBalance($a)))) ?> <?= e($a['currency']) ?></td></tr><?php endforeach; ?>
        <?php if (!$fxAccounts): ?><tr><td class="text-stone-500">Dövizli cari yok.</td></tr><?php endif; ?></tbody></table></div>
    <div class="card"><div class="card-h">Kayıtlı kurlar</div><table class="tbl">
        <thead><tr><th>Tarih</th><th>Döviz</th><th class="num">Döviz alış</th><th class="num">Döviz satış</th><th>Kaynak</th></tr></thead><tbody>
        <?php foreach ($rates as $r): ?><tr><td><?= e(Fmt::date($r['date'])) ?></td><td><?= e($r['currency']) ?></td><td class="num"><?= e($trim($r['buying'])) ?></td><td class="num"><?= e($trim($r['selling'])) ?></td><td class="text-xs text-stone-500"><?= e($r['source']) ?></td></tr><?php endforeach; ?>
        <?php if (!$rates): ?><tr><td colspan="5" class="text-stone-500">Henüz kur çekilmedi.</td></tr><?php endif; ?></tbody></table></div>
</div>
<div class="card mt-6"><div class="card-h">TCMB'ye ulaşılamazsa: kuru elle gir</div><div class="card-b">
    <p class="text-sm text-stone-600 mb-3">TCMB sitesi bazı yurt dışı sunuculardan erişimi kısıtlayabilir. Bu durumda tcmb.gov.tr'de yayımlanan o günün EUR kurunu buraya girin; kayıt "MANUEL" kaynağıyla saklanır ve işlem kaydına yazılır.</p>
    <form method="POST" action="<?= e(route('fx.manual')) ?>" class="flex flex-wrap gap-3 items-end"><?= csrf_field() ?>
        <label class="text-sm">Tarih<input class="input block" type="date" name="date" value="<?= e(old('date', date('Y-m-d'))) ?>" required><?= error_for('date') ?></label>
        <label class="text-sm">Döviz alış<input class="input block" name="buying" inputmode="decimal" placeholder="50,2859" value="<?= e(old('buying')) ?>" required><?= error_for('buying') ?></label>
        <label class="text-sm">Döviz satış<input class="input block" name="selling" inputmode="decimal" placeholder="50,3765" value="<?= e(old('selling')) ?>" required><?= error_for('selling') ?></label>
        <button class="btn-ghost">Kaydet</button></form></div></div>
