@extends('layouts.app')
@section('title', $product->code . ' · ' . $product->name)
@section('content')
@php use App\Support\Fmt;
    $typeLabels = ['opening' => 'Açılış', 'sale' => 'Satış (irsaliye)', 'transfer_in' => 'Transfer giriş', 'transfer_out' => 'Transfer çıkış', 'count_adjustment' => 'Sayım farkı', 'purchase' => 'Alış', 'return' => 'İade']; @endphp
<div class="grid lg:grid-cols-3 gap-6 mb-6">
    <div class="card">
        <div class="card-h">Stok {{ $at ? '(' . Fmt::date($at) . ' gün sonu)' : '(güncel)' }}</div>
        <div class="card-b">
            @foreach($warehouses as $w)<div class="flex justify-between py-1.5 border-b border-stone-100"><span>{{ $w->name }}</span><span class="tabular-nums font-medium">{{ Fmt::qty($levels[$w->id]) }} {{ $product->unit }}</span></div>@endforeach
            <div class="flex justify-between pt-2 font-semibold"><span>Toplam</span><span class="tabular-nums">{{ Fmt::qty($levels->sum()) }} {{ $product->unit }}</span></div>
            <form class="mt-4 flex gap-2"><input type="date" name="tarih" value="{{ $at }}" class="input"><button class="btn-ghost">Geçmiş tarih</button></form>
            <p class="text-xs text-stone-500 mt-2">Stok saklanmaz; seçilen tarihe kadarki hareketlerin toplamıdır.</p>
        </div>
    </div>
    <div class="card"><div class="card-h">Ürün bilgisi</div><dl class="card-b text-sm space-y-1.5">
        <div class="flex justify-between"><dt class="text-stone-500">Kategori</dt><dd>{{ $product->category }}</dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Temel birim</dt><dd>{{ $product->unit }}</dd></div>
        @foreach($product->units as $u)<div class="flex justify-between"><dt class="text-stone-500">Ek birim</dt><dd>1 {{ $u->unit }} = {{ rtrim(rtrim(number_format($u->factor_num / $u->factor_den, 4, ',', ''), '0'), ',') }} {{ $product->unit }}</dd></div>@endforeach
        <div class="flex justify-between"><dt class="text-stone-500">Alış / Satış</dt><dd>{{ Fmt::tl($product->cost_price) }} / {{ Fmt::tl($product->sale_price) }}</dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">KDV</dt><dd>%{{ $product->vat_rate }}</dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Kritik stok</dt><dd>{{ Fmt::qty($product->critical_stock) }}</dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Barkod</dt><dd class="font-mono">{{ $product->barcode ?? '—' }}</dd></div>
        <div class="flex justify-between"><dt class="text-stone-500">Tedarikçi</dt><dd>{{ $product->supplier?->name ?? '—' }}</dd></div>
    </dl></div>
    @can('stock.move')
    <div class="space-y-4">
        <form method="POST" action="{{ route('products.transfer', $product) }}" class="card card-b space-y-2">@csrf
            <div class="font-semibold">Depolar arası transfer</div>
            <div class="grid grid-cols-2 gap-2">
                <select name="from" class="input">@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->code }}'dan</option>@endforeach</select>
                <select name="to" class="input">@foreach($warehouses->reverse() as $w)<option value="{{ $w->id }}">{{ $w->code }}'a</option>@endforeach</select>
                <input name="qty" class="input" placeholder="Miktar" inputmode="decimal" required>
                <select name="unit" class="input">@foreach($product->sellableUnits() as $u)<option>{{ $u }}</option>@endforeach</select>
            </div>
            <button class="btn-primary">Transfer et</button>
        </form>
        <form method="POST" action="{{ route('products.count', $product) }}" class="card card-b space-y-2">@csrf
            <div class="font-semibold">Sayım girişi <span class="text-xs font-normal text-stone-500">({{ $product->unit }})</span></div>
            <div class="grid grid-cols-2 gap-2">
                <select name="warehouse_id" class="input">@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->code }}</option>@endforeach</select>
                <input name="qty" class="input" placeholder="Sayılan" inputmode="decimal" required>
            </div>
            <button class="btn-ghost">Farkı kaydet</button>
        </form>
    </div>
    @endcan
</div>
<div class="card overflow-x-auto"><div class="card-h">Stok hareketleri</div><table class="tbl">
    <thead><tr><th>Tarih</th><th>Depo</th><th>Hareket</th><th>Belge / not</th><th class="num">Miktar ({{ $product->unit }})</th></tr></thead>
    <tbody>@foreach($movements as $m)
        <tr><td>{{ $m->moved_at->format('d.m.Y H:i') }}</td><td>{{ $m->warehouse->code }}</td><td>{{ $typeLabels[$m->type] ?? $m->type }}</td><td>{{ $m->note }}</td>
            <td class="num {{ $m->qty < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ $m->qty > 0 ? '+' : '' }}{{ Fmt::qty($m->qty) }}</td></tr>
    @endforeach</tbody></table></div>
<div class="mt-4">{{ $movements->links() }}</div>
@endsection
