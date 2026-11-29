@extends('layouts.app')
@section('title', 'Eski Kayıt Aktarım Raporu')
@section('actions')@if($run)<a class="btn-primary" href="{{ route('import.download') }}">Excel olarak indir</a>@endif @endsection
@section('content')
@if(!$run)<div class="card card-b">Henüz aktarım yapılmadı. <code>php artisan demirtas:setup</code></div>@else
<p class="text-sm text-stone-600 mb-4">Kaynak: {{ $run->file_name }} · {{ \App\Support\Fmt::date($run->created_at) }} · Aktarım tekrar çalıştırılabilir; kayıtlar çoğalmaz.</p>
<div class="grid md:grid-cols-2 gap-4 mb-6">
    @foreach($summary as $sheet => $counts)
        <div class="card card-b"><div class="font-semibold mb-2">{{ $sheet }}</div>
            @foreach($counts as $k => $v)<div class="flex justify-between text-sm py-0.5"><span>{{ $k }}</span><span class="tabular-nums font-medium">{{ $v }}</span></div>@endforeach
        </div>
    @endforeach
</div>
<details class="card card-b mb-6"><summary class="font-semibold cursor-pointer">Varsayımlar ({{ count($assumptions) }})</summary>
    <ul class="list-disc pl-5 mt-3 text-sm space-y-1">@foreach($assumptions as $a)<li>{{ $a }}</li>@endforeach</ul></details>
<form class="card p-3 mb-4 flex flex-wrap gap-2 items-center">
    <select name="sayfa" class="input w-auto"><option value="">Tüm sayfalar</option><option @selected(request('sayfa')==='Cariler')>Cariler</option><option @selected(request('sayfa')==='Ürünler')>Ürünler</option></select>
    <select name="durum" class="input w-auto"><option value="">Tüm durumlar</option>@foreach(['AKTARILDI','DÜZELTİLEREK AKTARILDI','BİRLEŞTİRİLDİ','AKTARILAMADI'] as $s)<option @selected(request('durum')===$s)>{{ $s }}</option>@endforeach</select>
    <label class="text-sm flex items-center gap-1"><input type="checkbox" name="uyarili" value="1" @checked(request('uyarili'))> Sadece uyarılı</label>
    <button class="btn-ghost">Filtrele</button>
</form>
<div class="card overflow-x-auto"><table class="tbl">
    <thead><tr><th>Sayfa</th><th>Satır</th><th>Eski kod</th><th>Ad</th><th>Durum</th><th>Sistemdeki kod</th><th>Düzeltmeler</th><th>Uyarılar</th></tr></thead>
    <tbody>@foreach($rows as $r)
        @php $c = ['AKTARILDI' => 'bg-emerald-100 text-emerald-800', 'DÜZELTİLEREK AKTARILDI' => 'bg-amber-100 text-amber-800', 'BİRLEŞTİRİLDİ' => 'bg-sky-100 text-sky-800', 'AKTARILAMADI' => 'bg-red-100 text-red-800'][$r->status] ?? ''; @endphp
        <tr><td>{{ $r->sheet }}</td><td class="num">{{ $r->excel_row }}</td><td class="font-mono text-xs">{{ $r->original_code ?? '(boş)' }}</td><td>{{ $r->name }}</td>
            <td><span class="badge {{ $c }}">{{ $r->status }}</span></td><td class="font-mono text-xs">{{ $r->new_code }}</td>
            <td class="text-xs">@foreach(array_filter(explode("\n", (string) $r->corrections)) as $x)<div>• {{ $x }}</div>@endforeach</td>
            <td class="text-xs text-amber-800">@foreach(array_filter(explode("\n", (string) $r->warnings)) as $x)<div>• {{ $x }}</div>@endforeach</td></tr>
    @endforeach</tbody></table></div>
<div class="mt-4">{{ $rows->links() }}</div>
@endif
@endsection
