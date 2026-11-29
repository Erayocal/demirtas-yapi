@extends('layouts.app')
@section('title', $account->code . ' · ' . $account->name)
@section('actions')
    @can('statements.view')<a class="btn-ghost" href="{{ route('accounts.statement', [$account, 'from' => $from, 'to' => $to]) }}">Ekstre PDF</a>@endcan
    @can('payments.manage')@if($account->type==='customer')<a class="btn-ghost" href="{{ route('payments.create', ['cari' => $account->id]) }}">Tahsilat gir</a>@endif @endcan
    @can('orders.create')@if($account->type==='customer' && !$account->sales_blocked)<a class="btn-primary" href="{{ route('orders.create', ['cari' => $account->id]) }}">+ Sipariş</a>@endif @endcan
    @can('accounts.manage')<a class="btn-ghost" href="{{ route('accounts.edit', $account) }}">Düzenle</a>@endcan
@endsection
@section('content')
@php use App\Support\Fmt; $bal = $account->balance(); @endphp
@if($account->sales_blocked)<div class="mb-4 rounded-lg bg-red-50 border border-red-300 px-4 py-3 text-sm text-red-800 font-medium">SATIŞA BLOKELİ — {{ $account->note }}</div>@endif
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="kpi"><div class="kpi-l">Bakiye</div><div class="kpi-v {{ $bal < 0 ? 'text-emerald-700' : '' }}">{{ Fmt::balance($bal) }}</div>
        @if($account->currency !== 'TRY')<div class="text-xs text-stone-500">Döviz: {{ Fmt::tl(abs($account->fxBalance())) }} {{ $account->currency }}</div>@endif</div>
    @if($account->type === 'customer')
        <div class="kpi"><div class="kpi-l">Risk limiti</div><div class="kpi-v">{{ $account->risk_unlimited ? 'Limitsiz' : Fmt::tl($account->risk_limit) }}</div></div>
        <div class="kpi"><div class="kpi-l">Toplam risk</div><div class="kpi-v {{ !$account->risk_unlimited && $exposure > $account->risk_limit ? 'text-red-700' : '' }}">{{ Fmt::tl($exposure) }}</div><div class="text-xs text-stone-500">bakiye + portföy çekleri + açık siparişler</div></div>
        <div class="kpi"><div class="kpi-l">Vade / satışçı</div><div class="kpi-v text-lg">{{ $account->payment_term_days }} gün</div><div class="text-xs text-stone-500">{{ $account->salesperson?->name ?? 'atanmamış' }}</div></div>
    @endif
</div>
<div class="grid lg:grid-cols-3 gap-6">
    <div class="card lg:col-span-2">
        <div class="card-h">Cari hareketler
            <form class="flex gap-2 text-sm font-normal"><input type="date" name="from" value="{{ $from }}" class="input w-auto py-1"><input type="date" name="to" value="{{ $to }}" class="input w-auto py-1"><button class="btn-ghost py-1">Filtrele</button></form></div>
        <div class="overflow-x-auto"><table class="tbl">
            <thead><tr><th>Tarih</th><th>Vade</th><th>Açıklama</th><th class="num">Borç</th><th class="num">Alacak</th><th class="num">Bakiye</th></tr></thead>
            <tbody>
            <tr class="bg-stone-50"><td colspan="5" class="text-stone-600">Devir ({{ Fmt::date($from) }} öncesi)</td><td class="num">{{ Fmt::balance($statement['opening']) }}</td></tr>
            @foreach ($statement['lines'] as $l)
                <tr><td>{{ Fmt::date($l['tx']->date) }}</td><td>{{ Fmt::date($l['tx']->due_date) }}</td>
                    <td>@if($l['tx']->document_type === \App\Models\Invoice::class)<a class="hover:underline" href="{{ route('invoices.show', $l['tx']->document_id) }}">{{ $l['tx']->description }}</a>@else{{ $l['tx']->description }}@endif
                        @if($l['tx']->fx_amount)<span class="text-xs text-stone-500">({{ Fmt::tl(abs($l['tx']->fx_amount)) }} {{ $l['tx']->currency }} × {{ rtrim(rtrim($l['tx']->fx_rate, '0'), '.') }})</span>@endif</td>
                    <td class="num">{{ $l['tx']->debit ? Fmt::tl($l['tx']->debit) : '' }}</td><td class="num">{{ $l['tx']->credit ? Fmt::tl($l['tx']->credit) : '' }}</td><td class="num">{{ Fmt::balance($l['balance']) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
    <div class="space-y-6">
        @if($valuation)
        <div class="card"><div class="card-h">{{ $account->currency }} cari · kur durumu</div><div class="card-b text-sm space-y-1.5">
            <div class="flex justify-between"><span>Açık bakiye</span><span class="tabular-nums font-medium">{{ Fmt::tl(abs($valuation['fx'])) }} {{ $account->currency }}</span></div>
            <div class="flex justify-between"><span>Defterdeki TL (işlem kurlarıyla)</span><span class="tabular-nums">{{ Fmt::tl(abs($valuation['book'])) }} ₺</span></div>
            @if($valuation['rate'])
                <div class="flex justify-between"><span>Bugünkü TCMB kuru</span><span class="tabular-nums">{{ rtrim(rtrim($valuation['rate'], '0'), '.') }}</span></div>
                <div class="flex justify-between"><span>Bugünkü kurla TL</span><span class="tabular-nums">{{ Fmt::tl(abs($valuation['current'])) }} ₺</span></div>
                <div class="flex justify-between font-medium {{ $valuation['difference'] < 0 ? 'text-red-700' : 'text-emerald-700' }}"><span>Bugün kapatılsa kur farkı</span>
                    <span class="tabular-nums">{{ $valuation['difference'] < 0 ? 'gider ' : 'gelir ' }}{{ Fmt::tl(abs($valuation['difference'])) }} ₺</span></div>
            @else<div class="text-amber-700">TCMB kuruna şu an ulaşılamadı.</div>@endif
        </div></div>
        @can('payments.manage')
        <form method="POST" action="{{ route('fx.purchase', $account) }}" class="card card-b space-y-2">@csrf
            <div class="font-semibold">Alış faturası ({{ $account->currency }})</div>
            <div class="grid grid-cols-2 gap-2"><input name="document_no" class="input" placeholder="Fatura no" required>
                <input type="date" name="date" class="input" value="{{ now()->toDateString() }}" required>
                <input name="amount" class="input col-span-2" placeholder="Tutar ({{ $account->currency }})" inputmode="decimal" required></div>
            <p class="text-xs text-stone-500">Kur, fatura tarihindeki TCMB döviz {{ config('company.fx_rate_type') === 'selling' ? 'satış' : 'alış' }} kurundan otomatik alınır.</p>
            <button class="btn-primary">Faturayı işle</button>
        </form>
        <form method="POST" action="{{ route('fx.payment', $account) }}" class="card card-b space-y-2" data-confirm="Ödeme kaydedilecek ve kur farkı otomatik işlenecek. Devam?">@csrf
            <div class="font-semibold">Ödeme ({{ $account->currency }})</div>
            <div class="grid grid-cols-2 gap-2"><input name="amount" class="input" placeholder="Tutar ({{ $account->currency }})" inputmode="decimal" required>
                <input type="date" name="date" class="input" value="{{ now()->toDateString() }}" required>
                <select name="method" class="input col-span-2"><option value="transfer">Havale/EFT</option><option value="cash">Nakit</option></select></div>
            <p class="text-xs text-stone-500">Ödeme en eski faturadan başlayarak kapatır (FIFO); fatura kuru ile ödeme kuru arasındaki fark kur farkı olarak otomatik işlenir.</p>
            <button class="btn-primary">Ödemeyi kaydet</button>
        </form>
        @endcan
        @endif
        <div class="card"><div class="card-h">Kart bilgileri</div><dl class="card-b text-sm space-y-1.5">
            <div class="flex justify-between gap-3"><dt class="text-stone-500">{{ $account->tax_id_type ?? 'VKN/TCKN' }}</dt><dd class="font-mono">{{ $account->tax_id ?? '—' }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">Vergi dairesi</dt><dd>{{ $account->tax_office ?? '—' }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">Telefon</dt><dd>{{ $account->phone ?? '—' }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">E-posta</dt><dd>{{ $account->email ?? '—' }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-stone-500">İl / ilçe</dt><dd>{{ $account->city }} / {{ $account->district }}</dd></div>
            @if($account->note)<div class="pt-2 text-stone-700 border-t">{{ $account->note }}</div>@endif
        </dl></div>
        @if($orders->isNotEmpty())
        <div class="card"><div class="card-h">Son siparişler</div><table class="tbl"><tbody>
            @foreach($orders as $o)<tr><td><a class="hover:underline" href="{{ route('orders.show', $o) }}">{{ $o->number }}</a></td><td>@include('partials.status', ['status' => $o->status])</td><td class="num">{{ Fmt::tl($o->total) }}</td></tr>@endforeach
        </tbody></table></div>
        @endif
    </div>
</div>
@endsection
