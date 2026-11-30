<?php $title = 'Kalfa Demo Talepleri'; ?>
<p class="text-sm text-stone-600 mb-4">Tanıtım sitesinden gelen talepler. Kaynak/kampanya bilgisi UTM ve reklam tıklama kimliğinden (gclid/fbclid) gelir; çerez onayı olmasa da sunucuda kaydedilir.</p>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Tarih</th><th>Firma</th><th>Kişi</th><th>Telefon</th><th>İl</th><th>Saha</th><th>Kaynak / kampanya</th><th>Not</th></tr></thead>
    <tbody><?php foreach ($rows->items as $r): ?>
        <tr><td class="whitespace-nowrap"><?= e(Fmt::datetime($r['created_at'])) ?></td><td class="font-medium"><?= e($r['company']) ?></td><td><?= e($r['name']) ?><div class="text-xs text-stone-500"><?= e($r['email']) ?></div></td>
            <td><?= e($r['phone']) ?></td><td><?= e($r['city']) ?></td><td><?= e($r['field_sales']) ?></td>
            <td class="text-xs"><?= e($r['utm_source'] ?? 'doğrudan') ?> / <?= e($r['utm_medium']) ?><br><?= e($r['utm_campaign']) ?> <?= e($r['gclid'] ? '· gclid' : '') ?><?= e($r['fbclid'] ? '· fbclid' : '') ?></td><td class="text-xs"><?= e($r['message']) ?></td></tr>
    <?php endforeach; ?><?php if (!$rows->items): ?><tr><td colspan="8" class="text-stone-500">Henüz demo talebi yok.</td></tr><?php endif; ?></tbody></table></div>
<div class="mt-4"><?= $rows->links() ?></div>

