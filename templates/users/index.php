<?php $title = 'Kullanıcılar';
ob_start(); ?><a class="btn-primary" href="<?= e(route('users.create')) ?>">Yeni kullanıcı</a><?php $actions = ob_get_clean(); ?>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Ad soyad</th><th>E-posta</th><th>Rol</th><th>Durum</th><th class="num">Atanmış cari</th><th></th></tr></thead>
    <tbody><?php foreach ($users as $u): ?>
        <tr class="<?= $u['is_active'] ? '' : 'text-stone-400' ?>"><td><?= e($u['name']) ?></td><td><?= e($u['email']) ?></td><td><?= e(\App\Support\Permissions::ROLES[$u['role']] ?? $u['role']) ?></td>
            <td><?= $u['is_active'] ? '<span class="badge bg-emerald-100 text-emerald-800">Aktif</span>' : '<span class="badge bg-stone-200 text-stone-700">Pasif</span>' ?></td>
            <td class="num"><?= e($u['account_count']) ?></td><td><a class="text-brand-700 hover:underline" href="<?= e(route('users.edit', $u)) ?>">Düzenle</a></td></tr>
    <?php endforeach; ?></tbody></table></div>
<p class="text-xs text-stone-500 mt-3">Kullanıcı silinmez (geçmiş belgeler ona bağlı); pasif yapılınca oturumu ve mobil girişi hemen kapanır.</p>
