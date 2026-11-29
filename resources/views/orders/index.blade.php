@extends('layouts.app')
@section('title', isset($approvalMode) ? 'Patron Onayı Bekleyen Siparişler' : 'Siparişler')
@section('actions')@can('orders.create')<a href="{{ route('orders.create') }}" class="btn-primary">+ Yeni sipariş</a>@endcan @endsection
@section('content')
@php use App\Support\Fmt; @endphp
@unless(isset($approvalMode))
<form class="card p-3 mb-4 flex gap-2"><select name="durum" class="input w-auto"><option value="">Tüm durumlar</option>@foreach(\App\Models\Order::STATUSES as $k => $v)<option value="{{ $k }}" @selected(request('durum')===$k)>{{ $v }}</option>@endforeach</select><button class="btn-ghost">Filtrele</button></form>
@endunless
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>No</th><th>Tarih</th><th>Cari</th><th>Satışçı</th><th>Kaynak</th><th>Durum</th><th class="num">Tutar</th>@isset($approvalMode)<th>Gerekçe</th><th></th>@endisset</tr></thead>
    <tbody>@forelse($orders as $o)
        <tr><td><a class="font-medium hover:underline" href="{{ route('orders.show', $o) }}">{{ $o->number }}</a></td><td>{{ Fmt::date($o->order_date) }}</td><td>{{ $o->account->name }}</td>
            <td>{{ $o->salesperson?->name }}</td><td>{{ $o->source === 'mobile' ? 'Mobil' : 'Web' }}</td><td>@include('partials.status', ['status' => $o->status])</td><td class="num">{{ Fmt::tl($o->total) }}</td>
            @isset($approvalMode)<td class="text-xs text-amber-800">{{ $o->approval_reason }}</td>
                <td class="whitespace-nowrap"><form method="POST" action="{{ route('orders.approve', $o) }}" class="inline">@csrf<button name="karar" value="onay" class="btn-ok py-1">Onayla</button> <button name="karar" value="red" class="btn-danger py-1">Reddet</button></form></td>@endisset</tr>
    @empty<tr><td colspan="9" class="text-stone-500">Kayıt yok.</td></tr>@endforelse</tbody></table></div>
<div class="mt-4">{{ $orders->links() }}</div>
@endsection
