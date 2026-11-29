@extends('layouts.app')
@section('title', 'Faturalar')
@section('content')
@php use App\Support\Fmt; @endphp
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Fatura no</th><th>Tarih</th><th>Vade</th><th>Cari</th><th class="num">Matrah</th><th class="num">KDV</th><th class="num">Toplam</th><th></th></tr></thead>
    <tbody>@forelse($invoices as $i)
        <tr><td><a class="font-mono hover:underline" href="{{ route('invoices.show', $i) }}">{{ $i->number }}</a></td><td>{{ Fmt::date($i->issue_date) }}</td><td>{{ Fmt::date($i->due_date) }}</td>
            <td>{{ $i->account->name }}</td><td class="num">{{ Fmt::tl($i->tax_base_total) }}</td><td class="num">{{ Fmt::tl($i->vat_total) }}</td><td class="num font-medium">{{ Fmt::tl($i->grand_total) }}</td>
            <td><a class="text-xs text-brand-700 hover:underline" href="{{ route('invoices.ubl', $i) }}">UBL-TR XML</a></td></tr>
    @empty<tr><td colspan="8" class="text-stone-500">Henüz fatura yok.</td></tr>@endforelse</tbody></table></div>
<div class="mt-4">{{ $invoices->links() }}</div>
@endsection
