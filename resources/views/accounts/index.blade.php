@extends('layouts.app')
@section('title', 'Cariler')
@section('actions')
    @can('accounts.manage')<a href="{{ route('accounts.create') }}" class="btn-primary">+ Yeni cari</a>@endcan
@endsection
@section('content')
@php use App\Support\Fmt; @endphp
<form class="card p-3 mb-4 flex flex-wrap gap-2">
    <input name="q" value="{{ request('q') }}" placeholder="Ünvan, kod veya VKN" class="input max-w-xs">
    <select name="type" class="input w-auto"><option value="">Tümü</option><option value="customer" @selected(request('type')==='customer')>Müşteri</option><option value="supplier" @selected(request('type')==='supplier')>Tedarikçi</option></select>
    <button class="btn-ghost">Ara</button>
</form>
<div class="card overflow-x-auto">
<table class="tbl">
    <thead><tr><th>Kod</th><th>Ünvan</th><th>Tip</th><th>İl</th><th>Satışçı</th><th class="num">Bakiye (TL)</th><th class="num">Risk limiti</th><th></th></tr></thead>
    <tbody>
    @foreach ($accounts as $a)
        <tr>
            <td class="font-mono text-xs">{{ $a->code }}</td>
            <td><a href="{{ route('accounts.show', $a) }}" class="font-medium hover:underline">{{ $a->name }}</a>
                @if($a->sales_blocked)<span class="badge bg-red-100 text-red-800">bloke</span>@endif
                @if(!$a->is_active)<span class="badge bg-stone-200">pasif</span>@endif
                @if($a->cash_only)<span class="badge bg-amber-100 text-amber-800">peşin</span>@endif
                @if($a->currency !== 'TRY')<span class="badge bg-sky-100 text-sky-800">{{ $a->currency }}</span>@endif</td>
            <td>{{ $a->type === 'customer' ? 'Müşteri' : 'Tedarikçi' }}</td>
            <td>{{ $a->city }}</td>
            <td>{{ $a->salesperson?->name }}</td>
            <td class="num {{ $a->balance > 0 ? '' : 'text-emerald-700' }}">{{ Fmt::balance((int) $a->balance) }}</td>
            <td class="num">{{ $a->type === 'customer' ? ($a->risk_unlimited ? 'limitsiz' : Fmt::tl($a->risk_limit)) : '' }}</td>
            <td></td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>
<div class="mt-4">{{ $accounts->links() }}</div>
@endsection
