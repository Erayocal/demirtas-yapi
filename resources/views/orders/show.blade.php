@extends('layouts.app')
@section('title', 'Sipariş ' . $order->number)
@section('content')
@php use App\Support\Fmt; $uninvoiced = $order->dispatches->whereNull('invoice_id')->count(); @endphp
<div class="flex flex-wrap items-center gap-3 mb-4">
    @include('partials.status', ['status' => $order->status])
    <span class="text-sm text-stone-600"><a class="hover:underline font-medium" href="{{ route('accounts.show', $order->account) }}">{{ $order->account->name }}</a> · {{ Fmt::date($order->order_date) }} · {{ $order->salesperson?->name ?? '—' }} · {{ $order->source === 'mobile' ? 'Mobil' : 'Web' }}</span>
</div>
@if($order->status === 'pending_approval')
    <div class="card card-b mb-4 border-amber-300 bg-amber-50 flex flex-wrap items-center justify-between gap-3">
        <div class="text-sm text-amber-900"><b>Patron onayı gerekiyor:</b> {{ $order->approval_reason }}</div>
        @can('orders.approve')<form method="POST" action="{{ route('orders.approve', $order) }}" class="flex gap-2">@csrf<button name="karar" value="onay" class="btn-ok">Onayla</button><button name="karar" value="red" class="btn-danger">Reddet</button></form>@endcan
    </div>
@endif

<form method="POST" action="{{ route('orders.dispatch', $order) }}" class="card overflow-x-auto mb-6">@csrf
    <div class="card-h">Satırlar
        @if($order->isShippable())
            @can('dispatches.create')<span class="flex gap-2 items-center text-sm font-normal">
                <select name="warehouse_id" class="input w-auto py-1">@foreach($warehouses as $w)<option value="{{ $w->id }}" @selected($w->id === $order->warehouse_id)>{{ $w->code }}</option>@endforeach</select>
                <button class="btn-primary py-1">Seçilen miktarları sevk et (irsaliye)</button></span>@endcan
        @endif
    </div>
    <table class="tbl"><thead><tr><th>Ürün</th><th class="num">Sipariş</th><th class="num">Sevk edilen</th><th class="num">Kalan</th><th class="num">Birim fiyat</th><th class="num">İsk.</th><th class="num">KDV</th><th class="num">Net</th>@if($order->isShippable())<th class="num">Bugün sevk</th>@endif</tr></thead>
    <tbody>@foreach($order->lines as $i => $l)
        @php $conv = $l->product->converter(); $shipped = $conv->convert($l->shipped_base_qty, $l->product->unit, $l->unit); $rem = $l->qty - $shipped; $t = array_values($totals->lines)[$i]; @endphp
        <tr><td>{{ $l->product->code }} · {{ $l->product->name }}</td><td class="num">{{ Fmt::qty($l->qty) }} {{ $l->unit }}</td><td class="num">{{ Fmt::qty($shipped) }}</td>
            <td class="num {{ $rem > 0 ? 'font-medium' : 'text-stone-400' }}">{{ Fmt::qty($rem) }}</td><td class="num">{{ Fmt::tl($l->unit_price) }}</td>
            <td class="num">{{ $l->discount_bp ? '%' . rtrim(rtrim(number_format($l->discount_bp / 100, 2, ',', ''), '0'), ',') : '' }}</td><td class="num">%{{ $l->vat_rate }}</td><td class="num">{{ Fmt::tl($t->gross - $t->lineDiscount) }}</td>
            @if($order->isShippable())<td class="num">@if($rem > 0)<input name="qty[{{ $l->id }}]" class="input w-24 text-right py-1" inputmode="decimal" placeholder="{{ Fmt::qty($rem) }}">@endif</td>@endif</tr>
    @endforeach</tbody></table>
</form>

<div class="grid lg:grid-cols-2 gap-6">
    <div class="card"><div class="card-h">İrsaliyeler
        @can('invoices.create')
            <span class="flex gap-2">
            @if($uninvoiced)<form method="POST" action="{{ route('orders.invoice', $order) }}" data-confirm="Faturalanmamış {{ $uninvoiced }} irsaliye faturalanacak ve cari borçlanacak. Devam?">@csrf<button class="btn-primary py-1">İrsaliyeleri faturala</button></form>@endif
            @if($order->isShippable())<form method="POST" action="{{ route('orders.invoice', $order) }}" data-confirm="Kalan tüm miktar sevk edilip faturalanacak (stok düşer, cari borçlanır). Devam?">@csrf<input type="hidden" name="tumunu_sevk_et" value="1"><button class="btn-ghost py-1">Kalanı sevk et + faturala</button></form>@endif
            </span>
        @endcan</div>
        <table class="tbl"><tbody>@forelse($order->dispatches as $d)
            <tr><td>{{ $d->number }}</td><td>{{ $d->dispatched_at->format('d.m.Y H:i') }}</td><td>{{ $d->lines->count() }} kalem</td>
                <td>@if($d->invoice)<a class="text-brand-700 hover:underline" href="{{ route('invoices.show', $d->invoice) }}">{{ $d->invoice->number }}</a>@else<span class="badge bg-amber-100 text-amber-800">faturalanmadı</span>@endif</td></tr>
        @empty<tr><td class="text-stone-500">Henüz sevk yok.</td></tr>@endforelse</tbody></table>
    </div>
    <div class="card card-b text-sm space-y-1.5">
        <div class="flex justify-between"><span>Brüt</span><span class="tabular-nums">{{ Fmt::tl($totals->gross()) }}</span></div>
        <div class="flex justify-between"><span>Satır iskontoları</span><span class="tabular-nums">−{{ Fmt::tl($totals->lineDiscounts()) }}</span></div>
        @if($totals->generalDiscount)<div class="flex justify-between"><span>Genel iskonto @if($order->general_discount_type==='pct')(%{{ rtrim(rtrim($order->general_discount_value, '0'), '.') }})@endif</span><span class="tabular-nums">−{{ Fmt::tl($totals->generalDiscount) }}</span></div>@endif
        @foreach($totals->byVatRate as $r => $v)<div class="flex justify-between text-stone-600"><span>KDV %{{ $r }} (matrah {{ Fmt::tl($v['base']) }})</span><span class="tabular-nums">{{ Fmt::tl($v['vat']) }}</span></div>@endforeach
        <div class="flex justify-between font-semibold text-base border-t pt-2"><span>Genel toplam</span><span class="tabular-nums">{{ Fmt::tl($totals->grandTotal()) }} ₺</span></div>
        @if($order->note)<p class="text-stone-600 pt-2 border-t">{{ $order->note }}</p>@endif
    </div>
</div>
@endsection
