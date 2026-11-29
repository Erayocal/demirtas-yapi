@extends('layouts.app')
@section('title', 'Patron Paneli')
@section('actions')
    <form method="GET" class="flex gap-2"><input type="date" name="tarih" value="{{ $today }}" class="input w-auto"><button class="btn-ghost">Göster</button></form>
@endsection
@section('content')
@php use App\Support\Fmt; $maxWeek = max(1, max(array_map(fn($w) => $w['cheques'] + $w['invoices'], $forecast['weeks']))); @endphp

<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="kpi"><div class="kpi-l">Bugünkü satış</div><div class="kpi-v">{{ Fmt::tl($daily['sales']) }} ₺</div><div class="text-xs text-stone-500">{{ $daily['sales_count'] }} fatura · ay: {{ Fmt::tl($daily['month_sales']) }} ₺</div></div>
    <div class="kpi"><div class="kpi-l">Bugünkü tahsilat</div><div class="kpi-v">{{ Fmt::tl($daily['collections']) }} ₺</div>
        <div class="text-xs text-stone-500">@foreach ($daily['collections_by_method'] as $m => $v){{ \App\Models\Payment::METHODS[$m] }}: {{ Fmt::tl($v) }} @if(!$loop->last)· @endif @endforeach</div></div>
    <a href="{{ route('reports.aging', ['tarih' => $today]) }}" class="kpi hover:ring-2 ring-red-200 block">
        <div class="kpi-l">Vadesi geçen alacak</div><div class="kpi-v text-red-700">{{ Fmt::tl($aging['total'] - $aging['not_due']) }} ₺</div>
        <div class="text-xs text-stone-500">{{ $overdueCount }} müşteri · 90+ gün: {{ Fmt::tl($aging['90_plus']) }} ₺</div></a>
    <a href="{{ route('orders.approvals') }}" class="kpi hover:ring-2 ring-amber-200 block">
        <div class="kpi-l">Onay bekleyen sipariş</div><div class="kpi-v {{ $daily['orders_pending'] ? 'text-amber-600' : '' }}">{{ $daily['orders_pending'] }}</div>
        <div class="text-xs text-stone-500">risk limiti / peşin cari</div></a>
</div>

<div class="grid lg:grid-cols-5 gap-6 mb-6">
    <div class="card lg:col-span-3">
        <div class="card-h">Önümüzdeki 30 gün nakit girişi <span class="text-brand-700 tabular-nums">{{ Fmt::tl($forecast['total']) }} ₺</span></div>
        <div class="card-b space-y-3">
            @foreach ($forecast['weeks'] as $w)
                @php $sum = $w['cheques'] + $w['invoices']; @endphp
                <div>
                    <div class="flex justify-between text-xs text-stone-600 mb-1"><span>{{ Fmt::date($w['from']) }} – {{ Fmt::date($w['to']) }}</span><span class="tabular-nums font-medium">{{ Fmt::tl($sum) }} ₺</span></div>
                    <div class="flex h-3 rounded bg-stone-100 overflow-hidden">
                        <div class="bg-brand-600" style="width: {{ $w['cheques'] / $maxWeek * 100 }}%" title="Çek: {{ Fmt::tl($w['cheques']) }}"></div>
                        <div class="bg-sky-500" style="width: {{ $w['invoices'] / $maxWeek * 100 }}%" title="Açık fatura: {{ Fmt::tl($w['invoices']) }}"></div>
                    </div>
                </div>
            @endforeach
            <div class="flex gap-4 text-xs text-stone-500 pt-1"><span><span class="inline-block w-2.5 h-2.5 bg-brand-600 rounded-sm"></span> Çek vadeleri</span><span><span class="inline-block w-2.5 h-2.5 bg-sky-500 rounded-sm"></span> Vadesi gelen açık faturalar</span></div>
            <p class="text-xs text-stone-500 border-t pt-3">Vadesi geçmiş {{ Fmt::tl($forecast['overdue']) }} ₺ alacak tarihe bağlanamadığı için tahmine dahil edilmedi. Tahsilatlar faturalara FIFO ile düşülür; çekle kapanan fatura ikinci kez sayılmaz.</p>
        </div>
    </div>
    <div class="card lg:col-span-2">
        <div class="card-h">Yaşlandırma</div>
        <div class="card-b">
            @foreach (['not_due' => 'Vadesi gelmemiş', '0_30' => '0–30 gün', '31_60' => '31–60 gün', '61_90' => '61–90 gün', '90_plus' => '90+ gün'] as $k => $l)
                <div class="flex justify-between py-1.5 border-b border-stone-100 text-sm"><span>{{ $l }}</span><span class="tabular-nums {{ $k === '90_plus' ? 'text-red-700 font-semibold' : '' }}">{{ Fmt::tl($aging[$k]) }} ₺</span></div>
            @endforeach
            <div class="flex justify-between pt-2 text-sm font-semibold"><span>Toplam açık alacak</span><span class="tabular-nums">{{ Fmt::tl($aging['total']) }} ₺</span></div>
        </div>
    </div>
</div>

<div class="grid lg:grid-cols-2 gap-6">
    <div class="card">
        <div class="card-h">Vadesi geçen ilk 10 müşteri <a class="text-sm text-brand-700" href="{{ route('reports.aging') }}">Tümü →</a></div>
        <table class="tbl"><thead><tr><th>Cari</th><th class="num">Vadesi geçen</th><th class="num">90+</th></tr></thead><tbody>
        @forelse ($overdueTop as $r)
            <tr><td><a class="hover:underline" href="{{ route('accounts.show', $r['account']) }}">{{ $r['account']->name }}</a> @if($r['account']->sales_blocked)<span class="badge bg-red-100 text-red-800">bloke</span>@endif</td>
                <td class="num">{{ Fmt::tl($r['total'] - $r['buckets']['not_due']) }}</td><td class="num text-red-700">{{ Fmt::tl($r['buckets']['90_plus']) }}</td></tr>
        @empty <tr><td colspan="3" class="text-stone-500">Vadesi geçen alacak yok.</td></tr> @endforelse
        </tbody></table>
    </div>
    <div class="card">
        <div class="card-h">Bu ay ürün kârlılığı <span class="text-sm font-normal text-stone-500">ciro {{ Fmt::tl($profit['total_revenue']) }} · kâr {{ Fmt::tl($profit['total_profit']) }}</span></div>
        <table class="tbl"><thead><tr><th>Ürün</th><th class="num">Net satış</th><th class="num">Kâr</th><th class="num">Marj</th></tr></thead><tbody>
        @forelse ($profit['top'] as $p)
            <tr><td>{{ $p['code'] }} · {{ $p['name'] }} @if($p['missing_cost'])<span class="badge bg-amber-100 text-amber-800" title="Bazı satırlarda maliyet bilinmiyor">maliyet eksik</span>@endif</td>
                <td class="num">{{ Fmt::tl($p['revenue']) }}</td><td class="num {{ $p['profit'] < 0 ? 'text-red-700' : '' }}">{{ Fmt::tl($p['profit']) }}</td><td class="num">{{ $p['margin'] !== null ? '%'.number_format($p['margin'], 1, ',', '.') : '—' }}</td></tr>
        @empty <tr><td colspan="4" class="text-stone-500">Bu ay kesilmiş fatura yok.</td></tr> @endforelse
        </tbody></table>
        @if ($profit['losers'])<div class="px-5 py-3 text-sm text-red-700 border-t">Zararına satılan {{ count($profit['losers']) }} ürün var.</div>@endif
    </div>
</div>
@endsection
