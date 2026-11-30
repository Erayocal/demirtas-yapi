<?php
$title = 'İşlem Kaydı';
$names = \App\Core\Db::AUDITED;
$j = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE);
$cut = fn (string $s) => mb_strlen($s) > 160 ? mb_substr($s, 0, 157) . '...' : $s;
?>
<p class="text-sm text-stone-600 mb-4">Tüm ekleme, değişiklik ve giriş işlemleri. Bu kayıtlar uygulamadan değiştirilemez ve silinemez (veritabanı tetikleyicisi de engeller).</p>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Zaman</th><th>Kullanıcı</th><th>İşlem</th><th>Kayıt</th><th>Değişiklik</th><th>IP</th></tr></thead>
    <tbody><?php foreach ($logs->items as $l): $old = json_decode((string) $l['old_values'], true) ?? []; $new = json_decode((string) $l['new_values'], true); ?>
        <tr><td class="whitespace-nowrap"><?= e(date('d.m.Y H:i:s', strtotime($l['created_at']))) ?></td><td><?= e($l['user_name'] ?? 'sistem') ?></td><td><?= e($l['event']) ?></td>
            <td class="text-xs"><?= e($names[$l['auditable_type']] ?? $l['auditable_type']) ?><?= $l['auditable_id'] ? ' #' . e($l['auditable_id']) : '' ?></td>
            <td class="text-xs font-mono max-w-xl">
                <?php if ($l['event'] === 'updated'): ?><?php foreach ($new ?? [] as $k => $v): ?><div><?= e($k) ?>: <span class="text-red-700"><?= e($j($old[$k] ?? null)) ?></span> → <span class="text-emerald-700"><?= e($j($v)) ?></span></div><?php endforeach; ?>
                <?php elseif ($l['event'] === 'created'): ?><?= e($cut((string) $j($new))) ?>
                <?php elseif ($new !== null): ?><?= e($cut((string) $j($new))) ?><?php endif; ?></td>
            <td class="text-xs"><?= e($l['ip']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
<?= $logs->links() ?>
