<?php $c = ['pending_approval' => 'bg-amber-100 text-amber-800', 'approved' => 'bg-sky-100 text-sky-800', 'partially_shipped' => 'bg-violet-100 text-violet-800',
    'shipped' => 'bg-emerald-100 text-emerald-800', 'rejected' => 'bg-red-100 text-red-800', 'cancelled' => 'bg-stone-200 text-stone-700', 'closed' => 'bg-stone-200 text-stone-700'][$status] ?? 'bg-stone-100'; ?>
<span class="badge <?= e($c) ?>"><?= e(\App\Models\Order::STATUSES[$status] ?? $status) ?></span>
