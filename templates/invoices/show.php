<?php $isReturn = $invoice['direction'] === 'return';
$isPurchase = $invoice['direction'] === 'purchase';
$isPReturn = $invoice['direction'] === 'p_return';
$title = ($isReturn ? 'Satış iadesi ' : ($isPurchase ? 'Alış faturası ' : ($isPReturn ? 'Tedarikçiye iade faturası ' : 'Fatura '))) . $invoice['number']; ?>
<?php ob_start(); ?><?php if ($isPurchase && can('purchases.manage')): ?><a class="btn-ghost" href="<?= e(route('purchases.return', $invoice)) ?>">Tedarikçiye iade</a><?php endif; ?>
<?php if ($isPReturn): ?><a class="btn-ghost" href="<?= e(route('invoices.ubl', $invoice)) ?>">e-Fatura XML (İADE)</a><?php endif; ?>
<?php if (!$isReturn && !$isPurchase && !$isPReturn): ?><a class="btn-ghost" href="<?= e(route('invoices.ubl', $invoice)) ?>">e-Fatura XML (UBL-TR 1.2)</a>
    <?php if (can('invoices.create')): ?><a class="btn-ghost" href="<?= e(route('invoices.return', $invoice)) ?>">İade al</a><?php endif; ?><?php endif; ?><?php $actions = ob_get_clean(); ?>
<?php if ($isReturn && $original): ?><div class="card card-b mb-4 text-sm bg-amber-50 border-amber-200">Bu belge <a class="font-medium hover:underline" href="<?= e(route('invoices.show', $original)) ?>"><?= e($original['number']) ?></a> faturasının iadesidir. Gerekçe: <?= e($invoice['return_reason']) ?>. Cari bu tutar kadar alacaklandı, mal stoka geri alındı.
    <?php if ($invoice['return_document_type'] === 'invoice'): ?><br>Belge: müşterinin iade faturası <b><?= e($invoice['return_document_no']) ?></b>.
    <?php elseif ($invoice['return_document_type'] === 'expense_slip'): ?><br>Belge: gider pusulası <b><?= e($invoice['return_document_no']) ?></b> — <a class="font-medium text-brand-700 hover:underline" href="<?= e(route('invoices.slip', $invoice)) ?>">PDF indir (yazdırıp imzalatın)</a>.<?php endif; ?></div><?php endif; ?>
<?php if ($isPReturn && $original): ?><div class="card card-b mb-4 text-sm bg-amber-50 border-amber-200">Bu fatura, <a class="font-medium hover:underline" href="<?= e(route('invoices.show', $original)) ?>"><?= e($original['supplier_document_no']) ?></a> numaralı alış faturasının tedarikçiye iadesidir. Gerekçe: <?= e($invoice['return_reason']) ?>. Stok düştü, tedarikçi carisi borçlandı.</div><?php endif; ?>
<?php if ($isPurchase): ?><div class="card card-b mb-4 text-sm">Tedarikçinin fatura numarası: <b><?= e($invoice['supplier_document_no']) ?></b>. Tedarikçi bu tutar kadar alacaklandı.</div><?php endif; ?>
<?php if ($returns): ?><div class="card card-b mb-4 text-sm">İadeler: <?php foreach ($returns as $i => $rt): ?><?= $i ? ', ' : '' ?><a class="font-medium hover:underline" href="<?= e(route('invoices.show', $rt)) ?>"><?= e($rt['number']) ?></a> (<?= e(Fmt::date($rt['issue_date'])) ?>, <?= e(Fmt::tl((int) $rt['grand_total'])) ?> ₺)<?php endforeach; ?></div><?php endif; ?>
<div class="card card-b mb-6 grid md:grid-cols-4 gap-4 text-sm">
    <div><div class="label"><?= $isPurchase ? 'Satıcı (tedarikçi)' : ($isPReturn ? 'Alıcı (tedarikçi)' : 'Alıcı') ?></div><a class="font-medium hover:underline" href="<?= e(route('accounts.show', $account)) ?>"><?= e($account['name']) ?></a><div class="text-stone-500"><?= e($account['tax_id_type']) ?> <?= e($account['tax_id'] ?? '— (VKN yok!)') ?></div></div>
    <div><div class="label">Tarih / vade</div><?= e(Fmt::date($invoice['issue_date'])) ?> / <?= e(Fmt::date($invoice['due_date'])) ?></div>
    <div><div class="label">ETTN</div><span class="font-mono text-xs"><?= e($invoice['uuid']) ?></span></div>
    <div><div class="label">Durum</div><?= $invoice['status'] === 'issued' ? 'Kesildi' : 'İptal' ?></div>
</div>
<div class="card overflow-x-auto mb-6"><table class="tbl">
    <thead><tr><th>Ürün</th><th class="num">Miktar</th><th class="num">Birim fiyat</th><th class="num">Brüt</th><th class="num">Satır isk.</th><th class="num">Genel isk. payı</th><th class="num">Matrah</th><th class="num">KDV</th></tr></thead>
    <tbody><?php foreach ($lines as $l): ?>
        <tr><td><?= e($l['product_code']) ?> · <?= e($l['product_name']) ?></td><td class="num"><?= e(Fmt::qty((int) $l['qty'])) ?> <?= e($l['unit']) ?></td><td class="num"><?= e(Fmt::tl((int) $l['unit_price'])) ?></td><td class="num"><?= e(Fmt::tl((int) $l['gross'])) ?></td>
            <td class="num"><?= e(Fmt::tl((int) $l['line_discount'])) ?></td><td class="num"><?= e(Fmt::tl((int) $l['general_discount_share'])) ?></td><td class="num"><?= e(Fmt::tl((int) $l['tax_base'])) ?></td><td class="num">%<?= e($l['vat_rate']) ?> · <?= e(Fmt::tl((int) $l['vat'])) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
<div class="card card-b max-w-md ml-auto text-sm space-y-1.5">
    <div class="flex justify-between"><span>Brüt toplam</span><span class="tabular-nums"><?= e(Fmt::tl((int) $invoice['gross_total'])) ?></span></div>
    <div class="flex justify-between"><span>Satır iskontoları</span><span class="tabular-nums">−<?= e(Fmt::tl((int) $invoice['line_discount_total'])) ?></span></div>
    <?php if ((int) $invoice['general_discount_total']): ?><div class="flex justify-between"><span>Genel iskonto</span><span class="tabular-nums">−<?= e(Fmt::tl((int) $invoice['general_discount_total'])) ?></span></div><?php endif; ?>
    <?php foreach (json_decode($invoice['vat_breakdown'], true) as $r => $v): ?><div class="flex justify-between text-stone-600"><span>KDV %<?= e($r) ?> (matrah <?= e(Fmt::tl($v['base'])) ?>)</span><span class="tabular-nums"><?= e(Fmt::tl($v['vat'])) ?></span></div><?php endforeach; ?>
    <div class="flex justify-between font-semibold text-base border-t pt-2"><span><?= $isReturn ? 'İade tutarı (cariye alacak)' : ($isPurchase ? 'Tedarikçiye borcumuz' : ($isPReturn ? 'İade tutarı (borcumuzdan düşer)' : 'Ödenecek tutar')) ?></span><span class="tabular-nums"><?= e(Fmt::tl((int) $invoice['grand_total'])) ?> ₺</span></div>
</div>
