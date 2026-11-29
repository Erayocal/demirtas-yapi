@extends('layouts.app')
@section('title', 'Kritik Stok Uyarıları')
@section('content')
@php use App\Support\Fmt; @endphp
<p class="text-sm text-stone-600 mb-4">İki depo toplam stoğu kritik seviyenin altına düşmüş veya eşit ürünler (en acil en üstte).</p>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Kod</th><th>Ürün</th><th class="num">Toplam stok</th><th class="num">Kritik seviye</th><th class="num">Eksik</th><th>Tedarikçi</th></tr></thead>
    <tbody>@forelse($products as $p)
        <tr><td class="font-mono text-xs">{{ $p->code }}</td><td><a class="hover:underline" href="{{ route('products.show', $p) }}">{{ $p->name }}</a></td>
            <td class="num text-red-700">{{ Fmt::qty((int) $p->total_stock) }} {{ $p->unit }}</td><td class="num">{{ Fmt::qty($p->critical_stock) }}</td>
            <td class="num">{{ Fmt::qty($p->critical_stock - (int) $p->total_stock) }}</td><td>{{ $p->supplier?->name }}</td></tr>
    @empty<tr><td colspan="6" class="text-stone-500">Kritik seviyede ürün yok.</td></tr>@endforelse</tbody></table></div>
<div class="mt-4">{{ $products->links() }}</div>
@endsection
