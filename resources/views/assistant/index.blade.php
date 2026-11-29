@extends('layouts.app')
@section('title', 'Yapay Zekâ Asistanı')
@section('actions')@if($history)<form method="POST" action="{{ route('assistant.clear') }}">@csrf<button class="btn-ghost">Sohbeti temizle</button></form>@endif @endsection
@section('content')
<div class="max-w-3xl">
    <div class="card card-b mb-4 text-sm text-stone-600">
        Sorularınızı doğal dille yazın. Asistan yalnızca <b>veri okuyabilir</b>: kayıt ekleyemez, silemez, değiştiremez.
        Cevaplar sistemdeki gerçek verilerden hesaplanır; her cevabın altında hangi verinin kullanıldığı görünür.
        @unless($configured)<div class="mt-2 text-amber-800">Asistan henüz yapılandırılmadı: sunucuda GEMINI_API_KEY tanımlı değil.</div>@endunless
    </div>
    <div class="space-y-3 mb-4">
        @forelse($history as $m)
            @if($m['role'] === 'user')
                <div class="flex justify-end"><div class="max-w-[85%] rounded-xl bg-brand-600 text-white px-4 py-2.5 text-sm">{{ $m['text'] }}</div></div>
            @else
                <div class="card px-4 py-3 text-sm max-w-[95%]">
                    <div class="whitespace-pre-line leading-relaxed">{{ $m['text'] }}</div>
                    @if(!empty($m['tools']))<div class="mt-2 pt-2 border-t text-xs text-stone-500">Kullanılan veri:
                        @foreach($m['tools'] as $t)<span class="badge bg-stone-100 text-stone-700 font-mono">{{ $t['name'] }}({{ collect($t['args'])->map(fn($v, $k) => "$k: " . (is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)))->implode(', ') }})</span> @endforeach
                    </div>@endif
                </div>
            @endif
        @empty
            <div class="flex flex-wrap gap-2">@foreach($examples as $e)
                <form method="POST" action="{{ route('assistant.ask') }}">@csrf<input type="hidden" name="question" value="{{ $e }}"><button class="btn-ghost text-left">{{ $e }}</button></form>
            @endforeach</div>
        @endforelse
    </div>
    <form method="POST" action="{{ route('assistant.ask') }}" class="card p-3 flex gap-2" id="assistant-form">@csrf
        <input name="question" class="input" placeholder="Ör. Geçen haftaya göre çimento satışı ne durumda?" value="{{ old('question') }}" required maxlength="1000" autofocus autocomplete="off">
        <button class="btn-primary shrink-0">Sor</button>
    </form>
</div>
@endsection
