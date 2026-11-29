@extends('layouts.app')
@section('title', 'İşlem Kaydı')
@section('content')
<p class="text-sm text-stone-600 mb-4">Tüm ekleme, değişiklik, silme ve giriş işlemleri. Bu kayıtlar değiştirilemez ve silinemez.</p>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Zaman</th><th>Kullanıcı</th><th>İşlem</th><th>Kayıt</th><th>Değişiklik</th><th>IP</th></tr></thead>
    <tbody>@foreach($logs as $l)
        <tr><td class="whitespace-nowrap">{{ $l->created_at->format('d.m.Y H:i:s') }}</td><td>{{ $l->user?->name ?? 'sistem' }}</td><td>{{ $l->event }}</td>
            <td class="text-xs">{{ class_basename($l->auditable_type) }} #{{ $l->auditable_id }}</td>
            <td class="text-xs font-mono max-w-xl">
                @if($l->event === 'updated')@foreach($l->new_values ?? [] as $k => $v)<div>{{ $k }}: <span class="text-red-700">{{ json_encode($l->old_values[$k] ?? null, JSON_UNESCAPED_UNICODE) }}</span> → <span class="text-emerald-700">{{ json_encode($v, JSON_UNESCAPED_UNICODE) }}</span></div>@endforeach
                @elseif($l->event === 'created'){{ \Illuminate\Support\Str::limit(json_encode($l->new_values, JSON_UNESCAPED_UNICODE), 160) }}
                @elseif($l->event === 'deleted'){{ \Illuminate\Support\Str::limit(json_encode($l->old_values, JSON_UNESCAPED_UNICODE), 160) }}
                @else{{ json_encode($l->new_values, JSON_UNESCAPED_UNICODE) }}@endif</td>
            <td class="text-xs">{{ $l->ip }}</td></tr>
    @endforeach</tbody></table></div>
<div class="mt-4">{{ $logs->links() }}</div>
@endsection
