<?php $title = 'Veri yedeği'; ?>
<div class="card card-b max-w-2xl space-y-3 text-sm">
    <p>Tüm cari, ürün, stok, sipariş, fatura, tahsilat ve işlem kaydı verisini tek bir SQL dosyası olarak (sıkıştırılmış) indirir. Dosyayı güvenli bir yerde (şifreli disk veya bulut) saklayın; içinde ticari verileriniz vardır.</p>
    <p class="text-stone-600">Önerilen: haftada en az bir kez indirin. Barındırma tarafındaki otomatik veritabanı yedeği de açık tutulmalıdır (README → Canlıya alma). Geri yükleme: boş bir MySQL veritabanına dosyayı çalıştırıp <code>php bin/console setup</code>.</p>
    <?php if ($last): ?><p class="text-stone-500">Son indirme: <?= e(Fmt::datetime($last['created_at'])) ?> · <?= e($last['name'] ?? '') ?></p><?php endif; ?>
    <form method="POST" action="<?= e(route('backup')) ?>" class="flex flex-wrap gap-2 items-end"><?= csrf_field() ?>
        <div><label class="label">Parolanız (teyit)</label><input name="password" type="password" class="input" required autocomplete="current-password"></div>
        <button class="btn-primary">Yedeği indir</button></form>
</div>
