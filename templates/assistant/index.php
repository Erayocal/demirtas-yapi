<?php $title = 'Yapay Zekâ Asistanı'; ?>
<?php ob_start(); ?><?php if ($history): ?><form method="POST" action="<?= e(route('assistant.clear')) ?>"><?= csrf_field() ?><button class="btn-ghost">Sohbeti temizle</button></form><?php endif; ?><?php $actions = ob_get_clean(); ?>
<div class="max-w-3xl">
    <div class="card card-b mb-4 text-sm text-stone-600">
        Sorularınızı doğal dille yazın. Asistan yalnızca <b>veri okuyabilir</b>: kayıt ekleyemez, silemez, değiştiremez.
        Cevaplar sistemdeki gerçek verilerden hesaplanır; her cevabın altında hangi verinin kullanıldığı görünür.
        <?php if (!$configured): ?><div class="mt-2 text-amber-800">Asistan henüz yapılandırılmadı: sunucuda GEMINI_API_KEY tanımlı değil.</div><?php endif; ?>
    </div>
    <div class="space-y-3 mb-4">
        <?php foreach ($history as $m): ?>
            <?php if ($m['role'] === 'user'): ?>
                <div class="flex justify-end"><div class="max-w-[85%] rounded-xl bg-brand-600 text-white px-4 py-2.5 text-sm"><?= e($m['text']) ?></div></div>
            <?php else: ?>
                <div class="card px-4 py-3 text-sm max-w-[95%]">
                    <div class="whitespace-pre-line leading-relaxed"><?= e($m['text']) ?></div>
                    <?php if (!empty($m['tools'])): ?><div class="mt-2 pt-2 border-t text-xs text-stone-500">Kullanılan veri:
                        <?php foreach ($m['tools'] as $t): ?><span class="badge bg-stone-100 text-stone-700 font-mono"><?= e($t['name']) ?>(<?= e(implode(', ', array_map(fn ($k, $v) => "$k: " . (is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)), array_keys($t['args']), $t['args']))) ?>)</span> <?php endforeach; ?>
                    </div><?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (!$history): ?>
            <div class="flex flex-wrap gap-2"><?php foreach ($examples as $ex): ?>
                <form method="POST" action="<?= e(route('assistant.ask')) ?>"><?= csrf_field() ?><input type="hidden" name="question" value="<?= e($ex) ?>"><button class="btn-ghost text-left"><?= e($ex) ?></button></form>
            <?php endforeach; ?></div>
        <?php endif; ?>
    </div>
    <form method="POST" action="<?= e(route('assistant.ask')) ?>" class="card p-3 flex gap-2" id="assistant-form"><?= csrf_field() ?>
        <input name="question" class="input" placeholder="Ör. Geçen haftaya göre çimento satışı ne durumda?" value="<?= e(old('question')) ?>" required maxlength="1000" autofocus autocomplete="off">
        <button class="btn-primary shrink-0">Sor</button>
    </form>
</div>
