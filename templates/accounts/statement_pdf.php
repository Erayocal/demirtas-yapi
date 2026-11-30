<!DOCTYPE html>
<html lang="tr"><head><meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #1c1917; }
    h1 { font-size: 14pt; margin: 0 0 2px; } .muted { color: #78716c; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th { background: #f5f5f4; text-align: left; font-size: 8pt; padding: 5px; border-bottom: 1px solid #d6d3d1; }
    td { padding: 4px 5px; border-bottom: 1px solid #e7e5e4; }
    .r { text-align: right; white-space: nowrap; } .b { font-weight: bold; }
    .head td { border: none; padding: 0; vertical-align: top; }
</style></head>
<body>
<?php $layout = null; ?>
<table class="head"><tr>
    <td><h1>Demirtaş Yapı Market</h1><div class="muted">Merkez Depo · Sivas</div></td>
    <td class="r"><h1>CARİ HESAP EKSTRESİ</h1><div class="muted"><?= e(Fmt::date($from)) ?> – <?= e(Fmt::date($to)) ?> · Düzenlenme <?= e(date('d.m.Y H:i')) ?></div></td>
</tr></table>
<p style="margin-top:14px"><span class="b"><?= e($account['code']) ?> — <?= e($account['name']) ?></span><br>
<span class="muted"><?= e($account['tax_id_type'] ?? 'VKN') ?>: <?= e($account['tax_id'] ?? '—') ?> · V.D.: <?= e($account['tax_office'] ?? '—') ?> · <?= e($account['city']) ?>/<?= e($account['district']) ?></span></p>
<table>
    <thead><tr><th>Tarih</th><th>Vade</th><th>Açıklama</th><th class="r">Borç</th><th class="r">Alacak</th><th class="r">Bakiye</th></tr></thead>
    <tbody>
    <tr><td colspan="5">Devir bakiyesi</td><td class="r"><?= e(Fmt::balance($statement['opening'])) ?></td></tr>
    <?php foreach ($statement['lines'] as $l): ?>
        <tr><td><?= e(Fmt::date($l['tx']['date'])) ?></td><td><?= e(Fmt::date($l['tx']['due_date'])) ?></td><td><?= e($l['tx']['description']) ?></td>
            <td class="r"><?= e($l['tx']['debit'] ? Fmt::tl((int) $l['tx']['debit']) : '') ?></td><td class="r"><?= e($l['tx']['credit'] ? Fmt::tl((int) $l['tx']['credit']) : '') ?></td><td class="r"><?= e(Fmt::balance($l['balance'])) ?></td></tr>
    <?php endforeach; ?>
    <tr><td colspan="3" class="b">Dönem toplamı</td>
        <td class="r b"><?= e(Fmt::tl(array_sum(array_map(fn($l) => (int) $l['tx']['debit'], $statement['lines'])))) ?></td>
        <td class="r b"><?= e(Fmt::tl(array_sum(array_map(fn($l) => (int) $l['tx']['credit'], $statement['lines'])))) ?></td>
        <td class="r b"><?= e(Fmt::balance($statement['closing'])) ?></td></tr>
    </tbody>
</table>
<p class="muted" style="margin-top:14px">(B) firmamıza borçlu, (A) firmamızdan alacaklı bakiyeyi gösterir. Tutarlar TL'dir. Mutabakat için lütfen 15 gün içinde dönüş yapınız.</p>
</body></html>
