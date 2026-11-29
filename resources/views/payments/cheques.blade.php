@extends('layouts.app')
@section('title', 'Çek Portföyü')
@section('content')
@php use App\Support\Fmt; $labels = ['portfolio' => 'Portföyde', 'collected' => 'Tahsil edildi', 'bounced' => 'Karşılıksız']; @endphp
<form class="card p-3 mb-4 flex gap-2"><select name="durum" class="input w-auto">@foreach($labels + ['hepsi' => 'Hepsi'] as $k => $v)<option value="{{ $k }}" @selected(request('durum', 'portfolio')===$k)>{{ $v }}</option>@endforeach</select><button class="btn-ghost">Filtrele</button></form>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Vade</th><th>Cari</th><th>Banka / no</th><th class="num">Tutar</th><th>Durum</th><th></th></tr></thead>
    <tbody>@forelse($cheques as $c)
        @php $late = $c->cheque_status === 'portfolio' && $c->cheque_due_date->isPast(); @endphp
        <tr><td class="{{ $late ? 'text-red-700 font-medium' : '' }}">{{ Fmt::date($c->cheque_due_date) }} @if($late)<span class="badge bg-red-100 text-red-800">vadesi geldi</span>@endif</td>
            <td><a class="hover:underline" href="{{ route('accounts.show', $c->account) }}">{{ $c->account->name }}</a></td><td>{{ $c->cheque_bank }} {{ $c->cheque_number }}</td>
            <td class="num">{{ Fmt::tl($c->amount) }}</td><td>{{ $labels[$c->cheque_status] ?? '' }}</td>
            <td class="whitespace-nowrap">@if($c->cheque_status === 'portfolio')
                <form method="POST" action="{{ route('cheques.settle', $c) }}" class="inline" data-confirm="Çek tahsil edildi olarak işaretlenecek.">@csrf<button name="sonuc" value="tahsil" class="btn-ok py-1">Tahsil edildi</button></form>
                <form method="POST" action="{{ route('cheques.settle', $c) }}" class="inline" data-confirm="Çek karşılıksız işaretlenecek ve cari yeniden borçlandırılacak.">@csrf<button name="sonuc" value="karsiliksiz" class="btn-danger py-1">Karşılıksız</button></form>@endif</td></tr>
    @empty<tr><td colspan="6" class="text-stone-500">Kayıt yok.</td></tr>@endforelse</tbody></table></div>
<div class="mt-4">{{ $cheques->links() }}</div>
@endsection
