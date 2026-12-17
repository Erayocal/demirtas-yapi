<?php
use App\Support\Company;
$title = $account['code'] . ' · ' . $account['name'];
$isCustomer = $account['type'] === 'customer';
$limit = $account['risk_limit'] === null ? null : (int) $account['risk_limit'];
?>
<?php ob_start(); ?>
    <?php if (can('statements.view')): ?><a class="btn-ghost" href="<?= e(route('accounts.statement', $account, ['from' => $from, 'to' => $to])) ?>">Ekstre PDF</a><?php endif; ?>
    <?php if (can('payments.manage') && $isCustomer): ?><a class="btn-ghost" href="<?= e(route('payments.create', null, ['cari' => $account['id']])) ?>">Tahsilat gir</a><?php endif; ?>
    <?php if (can('orders.create') && $isCustomer && !$account['sales_blocked']): ?><a class="btn-primary" href="<?= e(route('orders.create', null, ['cari' => $account['id']])) ?>">+ Sipariş</a><?php endif; ?>
    <?php if (can('purchases.manage') && !$isCustomer && $account['currency'] === 'TRY'): ?><a class="btn-primary" href="<?= e(route('purchases.create', null, ['cari' => $account['id']])) ?>">+ Alış faturası</a><?php endif; ?>
    <?php if (can('accounts.manage')): ?><a class="btn-ghost" href="<?= e(route('accounts.edit', $account)) ?>">Düzenle</a><?php endif; ?>
<?php $actions = ob_get_clean(); ?>
<?php if ($account['sales_blocked']): ?><div class="mb-4 rounded-lg bg-red-50 border border-red-300 px-4 py-3 text-sm text-red-800 font-medium">SATIŞA BLOKELİ — <?= e($account['note']) ?></div><?php endif; ?>
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="kpi"><div class="kpi-l">Bakiye</div><div class="kpi-v <?= $balance < 0 ? 'text-emerald-700' : '' ?>"><?= e(Fmt::balance($balance)) ?></div>
        <?php if ($account['currency'] !== 'TRY'): ?><div class="text-xs text-stone-500">Döviz: <?= e(Fmt::tl(abs($fxBalance))) ?> <?= e($account['currency']) ?></div><?php endif; ?></div>
    <?php if ($isCustomer): ?>
        <div class="kpi"><div class="kpi-l">Risk limiti</div><div class="kpi-v"><?= e($account['risk_unlimited'] ? 'Limitsiz' : Fmt::tl($limit)) ?></div></div>
        <div class="kpi"><div class="kpi-l">Toplam risk</div><div class="kpi-v <?= !$account['risk_unlimited'] && $exposure > (int) $limit ? 'text-red-700' : '' ?>"><?= e(Fmt::tl($exposure)) ?></div><div class="text-xs text-stone-500">bakiye + portföy çekleri + açık siparişler</div></div>
        <div class="kpi"><div class="kpi-l">Vade / satışçı</div><div class="kpi-v text-lg"><?= e($account['payment_term_days']) ?> gün</div><div class="text-xs text-stone-500"><?= e($account['salesperson_name'] ?? 'atanmamış') ?></div></div>
    <?php endif; ?>
</div>
<div class="grid lg:grid-cols-3 gap-6">
    <div class="card lg:col-span-2">
        <div class="card-h">Cari hareketler
            <form class="flex gap-2 text-sm font-normal"><input type="date" name="from" value="<?= e($from) ?>" class="input w-auto py-1"><input type="date" name="to" value="<?= e($to) ?>" class="input w-auto py-1"><button class="btn-ghost py-1">Filtrele</button></form></div>
        <div class="overflow-x-auto"><table class="tbl">
            <thead><tr><th>Tarih</th><th>Vade</th><th>Açıklama</th><th class="num">Borç</th><th class="num">Alacak</th><th class="num">Bakiye</th></tr></thead>
            <tbody>
            <tr class="bg-stone-50"><td colspan="5" class="text-stone-600">Devir (<?= e(Fmt::date($from)) ?> öncesi)</td><td class="num"><?= e(Fmt::balance($statement['opening'])) ?></td></tr>
            <?php foreach ($statement['lines'] as $l): $t = $l['tx']; ?>
                <tr><td><?= e(Fmt::date($t['date'])) ?></td><td><?= e(Fmt::date($t['due_date'])) ?></td>
                    <td><?php if ($t['document_type'] === 'invoice' && can('invoices.view')): ?><a class="hover:underline" href="<?= e(route('invoices.show', $t['document_id'])) ?>"><?= e($t['description']) ?></a><?php else: ?><?= e($t['description']) ?><?php endif; ?>
                        <?php if ($t['fx_amount']): ?><span class="text-xs text-stone-500">(<?= e(Fmt::tl(abs((int) $t['fx_amount']))) ?> <?= e($t['currency']) ?> × <?= e(rtrim(rtrim((string) $t['fx_rate'], '0'), '.')) ?>)</span><?php endif; ?></td>
                    <td class="num"><?= $t['debit'] ? e(Fmt::tl((int) $t['debit'])) : '' ?></td><td class="num"><?= $t['credit'] ? e(Fmt::tl((int) $t['credit'])) : '' ?></td><td class="num"><?= e(Fmt::balance($l['balance'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <div class="space-y-6">
        <?php if ($valuation): ?>
        <div class="card"><div class="card-h"><?= e($account['currency']) ?> cari · kur durumu</div><div class="card-b text-sm space-y-1.5">
            <div class="flex justify-between"><span>Açık bakiye</span><span class="tabular-nums font-medium"><?= e(Fmt::tl(abs($valuation['fx']))) ?> <?= e($account['currency']) ?></span></div>
            <div class="flex justify-between"><span>Defterdeki TL (işlem kurlarıyla)</span><span class="tabular-nums"><?= e(Fmt::tl(abs($valuation['book']))) ?> ₺</span></div>
            <?php if ($valuation['rate']): ?>
                <div class="flex justify-between"><span>Bugünkü TCMB kuru</span><span class="tabular-nums"><?= e(rtrim(rtrim($valuation['rate'], '0'), '.')) ?></span></div>
                <div class="flex justify-between"><span>Bugünkü kurla TL</span><span class="tabular-nums"><?= e(Fmt::tl(abs($valuation['current']))) ?> ₺</span></div>
                <div class="flex justify-between font-medium <?= $valuation['difference'] < 0 ? 'text-red-700' : 'text-emerald-700' ?>"><span>Bugün kapatılsa kur farkı</span>
                    <span class="tabular-nums"><?= $valuation['difference'] < 0 ? 'gider ' : 'gelir ' ?><?= e(Fmt::tl(abs($valuation['difference']))) ?> ₺</span></div>
            <?php else: ?><div class="text-amber-700">TCMB kuruna şu an ulaşılamadı.</div><?php endif; ?>
        </div></div>
        <?php if (can('payments.manage')): ?>
        <form method="POST" action="<?= e(route('fx.purchase', $account)) ?>" class="card card-b space-y-2"><?= csrf_field() ?>
            <div class="font-semibold">Alış faturası (<?= e($account['currency']) ?>)</div>
            <div class="grid grid-cols-2 gap-2"><input name="document_no" class="input" placeholder="Fatura no" required>
                <input type="date" name="date" class="input" value="<?= e(date('Y-m-d')) ?>" required>
                <input name="amount" class="input col-span-2" placeholder="Tutar (<?= e($account['currency']) ?>)" inputmode="decimal" required></div>
            <p class="text-xs text-stone-500">Kur, fatura tarihindeki TCMB döviz <?= Company::get('fx_rate_type') === 'selling' ? 'satış' : 'alış' ?> kurundan otomatik alınır.</p>
            <button class="btn-primary">Faturayı işle</button>
        </form>
        <form method="POST" action="<?= e(route('fx.payment', $account)) ?>" class="card card-b space-y-2" data-confirm="Ödeme kaydedilecek ve kur farkı otomatik işlenecek. Devam?"><?= csrf_field() ?>
            <div class="font-semibold">Ödeme (<?= e($account['currency']) ?>)</div>
            <div class="grid grid-cols-2 gap-2"><input name="amount" class="input" placeholder="Tutar (<?= e($account['currency']) ?>)" inputmode="decimal" required>
                <input type="date" name="date" class="input" value="<?= e(date('Y-m-d')) ?>" required>
                <select name="method" class="input col-span-2"><option value="transfer">Havale/EFT</option><option value="cash">Nakit</option></select></div>
            <p class="text-xs text-stone-500">Ödeme en eski faturadan başlayarak kapatır (FIFO); fatura kuru ile ödeme kuru arasındaki fark kur farkı olarak otomatik işlenir.</p>
            <button class="btn-primary">Ödemeyi kaydet</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
        <?php if (can('purchases.manage') && !$isCustomer && $account['currency'] === 'TRY'): ?>
        <form method="POST" action="<?= e(route('purchases.pay', $account)) ?>" class="card card-b space-y-2" data-confirm="Tedarikçiye ödeme kaydedilecek. Devam?"><?= csrf_field() ?>
            <div class="font-semibold">Tedarikçiye ödeme (TL)</div>
            <div class="grid grid-cols-2 gap-2"><input name="amount" class="input" placeholder="Tutar (TL)" inputmode="decimal" required>
                <input type="date" name="date" class="input" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                <select name="method" class="input col-span-2"><?php foreach (\App\Services\PurchaseService::PAYMENT_METHODS as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select>
                <input name="cheque_number" class="input" placeholder="Çek no (kendi çekimizse)" maxlength="50">
                <input name="cheque_due_date" type="date" class="input" title="Çek vadesi">
                <input name="cheque_bank" class="input col-span-2" placeholder="Banka (kendi çekimizse)" maxlength="100">
                <input name="description" class="input col-span-2" placeholder="Açıklama (isteğe bağlı)" maxlength="255"></div>
            <button class="btn-primary">Ödemeyi kaydet</button>
        </form>
        <?php endif; ?>
        <?php if (can('statements.view') && \App\Core\Mailer::configured()): ?>
        <form method="POST" action="<?= e(route('accounts.statement.send', $account, ['from' => $from, 'to' => $to])) ?>" class="card card-b space-y-2"><?= csrf_field() ?>
            <div class="font-semibold">Ekstreyi e-postayla gönder</div>
            <input name="email" type="email" class="input" value="<?= e($account['email'] ?? '') ?>" placeholder="E-posta adresi" required>
            <p class="text-xs text-stone-500"><?= e(Fmt::date($from)) ?> – <?= e(Fmt::date($to)) ?> dönemi, PDF eki olarak (mutabakat için).</p>
            <button class="btn-ghost">Gönder</button>
        </form>
        <?php endif; ?>
        <div class="card"><div class="card-h">Kart bilgileri</div><dl class="card-b text-sm space-y-1.5">
            <div class="flex justify-between gap-3"><dt class="text-stone-500"><?= e($account['tax_id_type'] ?? 'VKN/TCKN') ?></dt><dd class="font-mono"><?= e($account['tax_id'] ?? '—') ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">Vergi dairesi</dt><dd><?= e($account['tax_office'] ?? '—') ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">Telefon</dt><dd><?= e($account['phone'] ?? '—') ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">E-posta</dt><dd><?= e($account['email'] ?? '—') ?></dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">İl / ilçe</dt><dd><?= e($account['city']) ?> / <?= e($account['district']) ?></dd></div>
            <?php if ($account['note']): ?><div class="pt-2 text-stone-700 border-t"><?= e($account['note']) ?></div><?php endif; ?>
        </dl></div>
        <?php if ($orders): ?>
        <div class="card"><div class="card-h">Son siparişler</div><table class="tbl"><tbody>
            <?php foreach ($orders as $o): ?><tr><td><a class="hover:underline" href="<?= e(route('orders.show', $o)) ?>"><?= e($o['number']) ?></a></td><td><?= \App\Core\View::partial('partials/status', ['status' => $o['status']]) ?></td><td class="num"><?= e(Fmt::tl((int) $o['total'])) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
</div>
