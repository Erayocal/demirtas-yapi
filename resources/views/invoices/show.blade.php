@extends('layouts.app')
@section('title', 'Fatura ' . $invoice->number)
@section('actions')<a class="btn-ghost" href="{{ route('invoices.ubl', $invoice) }}">e-Fatura XML (UBL-TR 1.2)</a>@endsection
@section('content')
@php use App\Support\Fmt; @endphp
<div class="card card-b mb-6 grid md:grid-cols-4 gap-4 text-sm">
    <div><div class="label">Alıcı</div><a class="font-medium hover:underline" href="{{ route('accounts.show', $invoice->account) }}">{{ $invoice->account->name }}</a><div class="text-stone-500">{{ $invoice->account->tax_id_type }} {{ $invoice->account->tax_id ?? '— (VKN yok!)' }}</div></div>
    <div><div class="label">Tarih / vade</div>{{ Fmt::date($invoice->issue_date) }} / {{ Fmt::date($invoice->due_date) }}</div>
    <div><div class="label">ETTN</div><span class="font-mono text-xs">{{ $invoice->uuid }}</span></div>
    <div><div class="label">Durum</div>{{ $invoice->status === 'issued' ? 'Kesildi' : 'İptal' }}</div>
</div>
<div class="card overflow-x-auto mb-6"><table class="tbl">
    <thead><tr><th>Ürün</th><th class="num">Miktar</th><th class="num">Birim fiyat</th><th class="num">Brüt</th><th class="num">Satır isk.</th><th class="num">Genel isk. payı</th><th class="num">Matrah</th><th class="num">KDV</th></tr></thead>
    <tbody>@foreach($invoice->lines as $l)
        <tr><td>{{ $l->product->code }} · {{ $l->product->name }}</td><td class="num">{{ Fmt::qty($l->qty) }} {{ $l->unit }}</td><td class="num">{{ Fmt::tl($l->unit_price) }}</td><td class="num">{{ Fmt::tl($l->gross) }}</td>
            <td class="num">{{ Fmt::tl($l->line_discount) }}</td><td class="num">{{ Fmt::tl($l->general_discount_share) }}</td><td class="num">{{ Fmt::tl($l->tax_base) }}</td><td class="num">%{{ $l->vat_rate }} · {{ Fmt::tl($l->vat) }}</td></tr>
    @endforeach</tbody></table></div>
<div class="card card-b max-w-md ml-auto text-sm space-y-1.5">
    <div class="flex justify-between"><span>Brüt toplam</span><span class="tabular-nums">{{ Fmt::tl($invoice->gross_total) }}</span></div>
    <div class="flex justify-between"><span>Satır iskontoları</span><span class="tabular-nums">−{{ Fmt::tl($invoice->line_discount_total) }}</span></div>
    @if($invoice->general_discount_total)<div class="flex justify-between"><span>Genel iskonto</span><span class="tabular-nums">−{{ Fmt::tl($invoice->general_discount_total) }}</span></div>@endif
    @foreach($invoice->vat_breakdown as $r => $v)<div class="flex justify-between text-stone-600"><span>KDV %{{ $r }} (matrah {{ Fmt::tl($v['base']) }})</span><span class="tabular-nums">{{ Fmt::tl($v['vat']) }}</span></div>@endforeach
    <div class="flex justify-between font-semibold text-base border-t pt-2"><span>Ödenecek tutar</span><span class="tabular-nums">{{ Fmt::tl($invoice->grand_total) }} ₺</span></div>
</div>
@endsection
