<?php use App\Support\Company; $layout = null; $vat = json_decode($ret['vat_breakdown'], true); ?>
<!DOCTYPE html>
<html lang="tr"><head><meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #1c1917; }
    h1 { font-size: 15pt; margin: 0; letter-spacing: 1px; } .muted { color: #57534e; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th { background: #f5f5f4; text-align: left; font-size: 8pt; padding: 5px; border: 1px solid #d6d3d1; }
    td { padding: 5px; border: 1px solid #d6d3d1; vertical-align: top; }
    .r { text-align: right; white-space: nowrap; } .b { font-weight: bold; }
    .plain td { border: none; padding: 2px 0; }
    .sign td { border: none; padding-top: 40px; width: 50%; text-align: center; }
</style></head>
<body>
<table class="plain"><tr>
    <td><b><?= e(Company::get('name')) ?></b><br><span class="muted"><?= e(Company::get('street')) ?> <?= e(Company::get('district')) ?>/<?= e(Company::get('city')) ?><br>
        <?= e(Company::get('tax_office')) ?> V.D. · VKN <?= e(Company::get('vkn')) ?></span></td>
    <td class="r"><h1>GİDER PUSULASI</h1><span class="muted">No: <?= e($ret['return_document_no']) ?><br>Tarih: <?= e(Fmt::date($ret['issue_date'])) ?></span></td>
</tr></table>
<p style="margin-top:14px"><span class="b">Malı iade eden:</span> <?= e($account['name']) ?><br>
<span class="muted"><?= e($account['tax_id_type'] ?? 'TCKN') ?>: <?= e($account['tax_id'] ?? '..............................') ?> · Adres: <?= e(trim(($account['district'] ?? '') . ' / ' . ($account['city'] ?? ''), ' /')) ?: '..............................' ?></span></p>
<p class="muted">Satış belgesi: <?= e($original['number'] ?? '') ?> (<?= e(Fmt::date($original['issue_date'] ?? null)) ?>) · İade gerekçesi: <?= e($ret['return_reason']) ?></p>
<table>
    <thead><tr><th>Mal</th><th class="r">Miktar</th><th class="r">Birim fiyat</th><th class="r">Tutar (KDV hariç)</th><th class="r">KDV</th></tr></thead>
    <tbody><?php foreach ($lines as $l): ?>
        <tr><td><?= e($l['product_code']) ?> · <?= e($l['product_name']) ?></td><td class="r"><?= e(Fmt::qty((int) $l['qty'])) ?> <?= e($l['unit']) ?></td>
            <td class="r"><?= e(Fmt::tl(intdiv((int) $l['tax_base'] * 1000, max(1, (int) $l['qty'])))) ?></td><td class="r"><?= e(Fmt::tl((int) $l['tax_base'])) ?></td><td class="r">%<?= e($l['vat_rate']) ?> · <?= e(Fmt::tl((int) $l['vat'])) ?></td></tr>
    <?php endforeach; ?>
    <tr><td colspan="3" class="b">Toplam</td><td class="r b"><?= e(Fmt::tl((int) $ret['tax_base_total'])) ?></td><td class="r b"><?= e(Fmt::tl((int) $ret['vat_total'])) ?></td></tr>
    <tr><td colspan="4" class="b">İade edilen tutar (KDV dahil)</td><td class="r b"><?= e(Fmt::tl((int) $ret['grand_total'])) ?> TL</td></tr>
    </tbody></table>
<p class="muted" style="margin-top:8px">Birim fiyat, satış faturasındaki iskontolar düşülmüş KDV hariç fiyattır. İade edilen malın KDV'si ayrıca gösterilmiştir (KDV Genel Uygulama Tebliği).</p>
<table class="sign"><tr><td>Malı teslim alan<br><b><?= e(Company::get('name')) ?></b><br>İmza</td><td>Malı iade eden<br><b><?= e($account['name']) ?></b><br>İmza</td></tr></table>
</body></html>
