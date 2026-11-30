<?php $layout = 'landing/layout'; ?>
<?php $title = 'Teşekkürler | Kalfa'; ?>
<?php $description = 'Demo talebiniz alındı.'; ?>
<?php $robots = 'noindex, nofollow'; ?>
<?php ob_start(); ?><meta name="kalfa-lead" content="<?= e($converted ? '1' : '0') ?>"><?php $head = ob_get_clean(); ?>

<section class="max-w-2xl mx-auto px-5 py-24 text-center">
    <div class="text-5xl">✅</div>
    <h1 class="text-3xl font-bold mt-4">Talebiniz alındı</h1>
    <p class="text-stone-600 mt-3">İş günü içinde sizi arayıp demo saatini birlikte belirleyeceğiz. Bu arada Excel cari ve ürün listelerinizi hazırlarsanız demoyu kendi verilerinizle yapabiliriz.</p>
    <a href="<?= e(route('landing')) ?>" class="btn-ghost mt-8">Ana sayfaya dön</a>
</section>

