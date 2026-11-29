@extends('layouts.app')
@section('title', 'Döviz & TCMB Kurları')
@section('actions')<form method="POST" action="{{ route('fx.rates') }}">@csrf<button class="btn-primary">Bugünün kurunu TCMB'den çek</button></form>@endsection
@section('content')
@php use App\Support\Fmt; @endphp
<p class="text-sm text-stone-600 mb-4">Kaynak: TCMB günlük kurları (tcmb.gov.tr/kurlar). Kurlar ilk ihtiyaç anında otomatik çekilir ve saklanır; hafta sonu/tatilde bir önceki iş gününün kuru kullanılır.
    İşlemlerde kullanılan kur: <b>döviz {{ $type === 'selling' ? 'satış' : 'alış' }}</b>.</p>
<div class="grid lg:grid-cols-2 gap-6">
    <div class="card"><div class="card-h">Dövizli cariler</div><table class="tbl"><tbody>
        @forelse($fxAccounts as $a)<tr><td><a class="hover:underline" href="{{ route('accounts.show', $a) }}">{{ $a->code }} · {{ $a->name }}</a></td><td>{{ $a->currency }}</td>
            <td class="num">{{ Fmt::tl(abs($a->fxBalance())) }} {{ $a->currency }}</td></tr>
        @empty<tr><td class="text-stone-500">Dövizli cari yok.</td></tr>@endforelse</tbody></table></div>
    <div class="card"><div class="card-h">Kayıtlı kurlar</div><table class="tbl">
        <thead><tr><th>Tarih</th><th>Döviz</th><th class="num">Döviz alış</th><th class="num">Döviz satış</th></tr></thead><tbody>
        @forelse($rates as $r)<tr><td>{{ Fmt::date($r->date) }}</td><td>{{ $r->currency }}</td><td class="num">{{ rtrim(rtrim($r->buying, '0'), '.') }}</td><td class="num">{{ rtrim(rtrim($r->selling, '0'), '.') }}</td></tr>
        @empty<tr><td colspan="4" class="text-stone-500">Henüz kur çekilmedi.</td></tr>@endforelse</tbody></table></div>
</div>
@endsection
