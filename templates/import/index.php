<?php $title = 'Eski Kayıt Aktarım Raporu'; ?>
<?php ob_start(); ?><?php if ($run): ?><a class="btn-primary" href="<?= e(route('import.download')) ?>">Excel olarak indir</a><?php endif; ?><?php $actions = ob_get_clean(); ?>
<?php if (!$run): ?><div class="card card-b">Henüz aktarım yapılmadı. <code>php bin/console setup</code></div><?php else: ?>
<p class="text-sm text-stone-600 mb-4">Kaynak: <?= e($run['file_name']) ?> · <?= e(Fmt::date($run['created_at'])) ?> · Aktarım tekrar çalıştırılabilir; kayıtlar çoğalmaz.</p>
<div class="grid md:grid-cols-2 gap-4 mb-6">
    <?php foreach ($summary as $sheet => $counts): ?>
        <div class="card card-b"><div class="font-semibold mb-2"><?= e($sheet) ?></div>
            <?php foreach ($counts as $k => $v): ?><div class="flex justify-between text-sm py-0.5"><span><?= e($k) ?></span><span class="tabular-nums font-medium"><?= e($v) ?></span></div><?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</div>
<details class="card card-b mb-6"><summary class="font-semibold cursor-pointer">Varsayımlar (<?= count($assumptions) ?>)</summary>
    <ul class="list-disc pl-5 mt-3 text-sm space-y-1"><?php foreach ($assumptions as $a): ?><li><?= e($a) ?></li><?php endforeach; ?></ul></details>
<form class="card p-3 mb-4 flex flex-wrap gap-2 items-center">
    <select name="sayfa" class="input w-auto"><option value="">Tüm sayfalar</option><?php foreach (['Cariler', 'Ürünler'] as $s): ?><option <?= $f['sayfa'] === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select>
    <select name="durum" class="input w-auto"><option value="">Tüm durumlar</option><?php foreach (['AKTARILDI', 'DÜZELTİLEREK AKTARILDI', 'BİRLEŞTİRİLDİ', 'AKTARILAMADI'] as $s): ?><option <?= $f['durum'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select>
    <label class="text-sm flex items-center gap-1"><input type="checkbox" name="uyarili" value="1" <?= $f['uyarili'] ? 'checked' : '' ?>> Sadece uyarılı</label>
    <button class="btn-ghost">Filtrele</button>
</form>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Sayfa</th><th>Satır</th><th>Eski kod</th><th>Ad</th><th>Durum</th><th>Sistemdeki kod</th><th>Düzeltmeler</th><th>Uyarılar</th></tr></thead>
    <tbody><?php foreach ($rows->items as $r):
        $c = ['AKTARILDI' => 'bg-emerald-100 text-emerald-800', 'DÜZELTİLEREK AKTARILDI' => 'bg-amber-100 text-amber-800', 'BİRLEŞTİRİLDİ' => 'bg-sky-100 text-sky-800', 'AKTARILAMADI' => 'bg-red-100 text-red-800'][$r['status']] ?? ''; ?>
        <tr><td><?= e($r['sheet']) ?></td><td class="num"><?= e($r['excel_row']) ?></td><td class="font-mono text-xs"><?= e($r['original_code'] ?? '(boş)') ?></td><td><?= e($r['name']) ?></td>
            <td><span class="badge <?= $c ?>"><?= e($r['status']) ?></span></td><td class="font-mono text-xs"><?= e($r['new_code']) ?></td>
            <td class="text-xs"><?php foreach (array_filter(explode("\n", (string) $r['corrections'])) as $x): ?><div>• <?= e($x) ?></div><?php endforeach; ?></td>
            <td class="text-xs text-amber-800"><?php foreach (array_filter(explode("\n", (string) $r['warnings'])) as $x): ?><div>• <?= e($x) ?></div><?php endforeach; ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
<?= $rows->links() ?>
<?php endif; ?>
