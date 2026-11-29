@extends('layouts.app')
@section('title', 'Kalfa Demo Talepleri')
@section('content')
<p class="text-sm text-stone-600 mb-4">Tanıtım sitesinden gelen talepler. Kaynak/kampanya bilgisi UTM ve reklam tıklama kimliğinden (gclid/fbclid) gelir; çerez onayı olmasa da sunucuda kaydedilir.</p>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Tarih</th><th>Firma</th><th>Kişi</th><th>Telefon</th><th>İl</th><th>Saha</th><th>Kaynak / kampanya</th><th>Not</th></tr></thead>
    <tbody>@forelse($rows as $r)
        <tr><td class="whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($r->created_at)->format('d.m.Y H:i') }}</td><td class="font-medium">{{ $r->company }}</td><td>{{ $r->name }}<div class="text-xs text-stone-500">{{ $r->email }}</div></td>
            <td>{{ $r->phone }}</td><td>{{ $r->city }}</td><td>{{ $r->field_sales }}</td>
            <td class="text-xs">{{ $r->utm_source ?? 'doğrudan' }} / {{ $r->utm_medium }}<br>{{ $r->utm_campaign }} {{ $r->gclid ? '· gclid' : '' }}{{ $r->fbclid ? '· fbclid' : '' }}</td><td class="text-xs">{{ $r->message }}</td></tr>
    @empty<tr><td colspan="8" class="text-stone-500">Henüz demo talebi yok.</td></tr>@endforelse</tbody></table></div>
<div class="mt-4">{{ $rows->links() }}</div>
@endsection
