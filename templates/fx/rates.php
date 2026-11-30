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
        <thead><tr><th>Tarih</th><th>Döviz</th><th class="num">Döviz alış</th><th class="num">Döviz satış</th></tr></thead><tbody>
        <?php foreach ($rates as $r): ?><tr><td><?= e(Fmt::date($r['date'])) ?></td><td><?= e($r['currency']) ?></td><td class="num"><?= e($trim($r['buying'])) ?></td><td class="num"><?= e($trim($r['selling'])) ?></td></tr><?php endforeach; ?>
        <?php if (!$rates): ?><tr><td colspan="4" class="text-stone-500">Henüz kur çekilmedi.</td></tr><?php endif; ?></tbody></table></div>
</div>
