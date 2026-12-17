<?php $title = 'Tedarikçiye iade · ' . $invoice['supplier_document_no']; ?>
<form method="POST" action="<?= e(route('purchases.return', $invoice)) ?>" class="card overflow-x-auto" data-confirm="İade faturası düzenlenecek: stok düşecek, tedarikçi borcumuz azalacak. Devam?"><?= csrf_field() ?>
    <div class="card-h"><?= e($account['name']) ?> · <?= e(Fmt::date($invoice['issue_date'])) ?> · <?= e(Fmt::tl((int) $invoice['grand_total'])) ?> ₺</div>
    <table class="tbl">
        <thead><tr><th>Ürün</th><th class="num">Faturadaki</th><th class="num">Daha önce iade</th><th class="num">İade miktarı</th></tr></thead>
        <tbody><?php foreach ($lines as $l): $left = (int) $l['qty'] - (int) $l['returned_qty']; ?>
            <tr><td><?= e($l['product_code']) ?> · <?= e($l['product_name']) ?></td><td class="num"><?= e(Fmt::qty((int) $l['qty'])) ?> <?= e($l['unit']) ?></td>
                <td class="num"><?= e(Fmt::qty((int) $l['returned_qty'])) ?></td>
                <td class="num"><?php if ($left > 0): ?><input name="qty[<?= e($l['id']) ?>]" class="input text-right w-28 ml-auto" inputmode="decimal" placeholder="en çok <?= e(Fmt::qty($left)) ?>"><?php else: ?>—<?php endif; ?></td></tr>
        <?php endforeach; ?></tbody></table>
    <div class="card-b grid md:grid-cols-3 gap-3 border-t border-stone-200">
        <div><label class="label">Malın çıkacağı depo</label><select name="warehouse_id" class="input"><?php foreach ($warehouses as $w): ?><option value="<?= e($w['id']) ?>"><?= e($w['name']) ?></option><?php endforeach; ?></select></div>
        <div class="md:col-span-2"><label class="label">Gerekçe (zorunlu)</label><input name="reason" class="input" required minlength="3" maxlength="255" placeholder="ör. Kusurlu parti, fazla gelen"></div>
        <div class="md:col-span-3 text-xs text-stone-500">İade faturasını biz düzenleriz (e-Fatura serimizden, İADE tipi, tedarikçinin faturasına atıfla). Tutar orijinal satırdan oransal hesaplanır.</div>
        <div><button class="btn-danger">İade faturasını düzenle</button></div>
    </div>
</form>
