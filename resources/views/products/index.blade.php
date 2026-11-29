@extends('layouts.app')
@section('title', 'Ürünler & Stok')
@section('content')
@php use App\Support\Fmt; @endphp
<form class="card p-3 mb-4 flex flex-wrap gap-2">
    <input name="q" value="{{ request('q') }}" placeholder="Ürün adı, kod veya barkod" class="input max-w-xs">
    <select name="kategori" class="input w-auto"><option value="">Tüm kategoriler</option>@foreach($categories as $c)<option @selected(request('kategori')===$c)>{{ $c }}</option>@endforeach</select>
    <button class="btn-ghost">Ara</button>
</form>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Kod</th><th>Ürün</th><th>Birim</th><th class="num">Satış (KDV hariç)</th><th class="num">KDV</th>
        @foreach($warehouses as $w)<th class="num">{{ $w->code }}</th>@endforeach<th class="num">Toplam</th></tr></thead>
    <tbody>
    @foreach ($products as $p)
        @php $lv = ($levels[$p->id] ?? collect())->pluck('qty', 'warehouse_id'); $tot = (int) $lv->sum(); @endphp
        <tr><td class="font-mono text-xs">{{ $p->code }}</td>
            <td>@can('stock.view')<a class="hover:underline" href="{{ route('products.show', $p) }}">{{ $p->name }}</a>@else{{ $p->name }}@endcan
                @if($p->critical_stock !== null && $tot <= $p->critical_stock)<span class="badge bg-red-100 text-red-800">kritik</span>@endif
                @if($p->sale_price === null)<span class="badge bg-amber-100 text-amber-800">fiyatsız</span>@endif</td>
            <td>{{ $p->unit }}</td><td class="num">{{ Fmt::tl($p->sale_price) }}</td><td class="num">%{{ $p->vat_rate }}</td>
            @foreach($warehouses as $w)<td class="num">{{ Fmt::qty((int) ($lv[$w->id] ?? 0)) }}</td>@endforeach
            <td class="num font-medium">{{ Fmt::qty($tot) }}</td></tr>
    @endforeach
    </tbody></table></div>
<div class="mt-4">{{ $products->links() }}</div>
@endsection
