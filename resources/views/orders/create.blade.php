@extends('layouts.app')
@section('title', 'Yeni Sipariş')
@section('content')
<script type="application/json" id="order-data">@json(['products' => $products, 'canSetPrice' => $canSetPrice])</script>
<form method="POST" action="{{ route('orders.store') }}" id="order-form" class="space-y-4">
    @csrf
    {{-- Formun her açılışında üretilen tekil anahtar: çift tıklama / yeniden gönderimde ikinci sipariş oluşmaz --}}
    <input type="hidden" name="client_uuid" id="client_uuid" value="{{ old('client_uuid', (string) \Illuminate\Support\Str::uuid()) }}">
    <div class="card card-b grid md:grid-cols-3 gap-4">
        <div class="md:col-span-2"><label class="label">Müşteri</label>
            <select name="account_id" class="input" required><option value="">Seçin…</option>
                @foreach($accounts as $a)<option value="{{ $a->id }}" @selected(old('account_id', $selected)==$a->id)>{{ $a->code }} · {{ $a->name }}</option>@endforeach</select></div>
        <div><label class="label">Sevk deposu</label><select name="warehouse_id" class="input">@foreach($warehouses as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach</select></div>
    </div>
    <div class="card overflow-x-auto">
        <div class="card-h">Satırlar <button type="button" class="btn-ghost py-1" data-add-line>+ Satır ekle</button></div>
        <datalist id="product-list">@foreach($products as $p)<option value="{{ $p['code'] }} · {{ $p['name'] }}"></option>@endforeach</datalist>
        <table class="tbl"><thead><tr><th class="w-2/5">Ürün</th><th>Birim</th><th class="num">Miktar</th><th class="num">Birim fiyat</th><th class="num">İsk. %</th><th class="num">KDV</th><th class="num">Net</th><th></th></tr></thead>
            <tbody id="lines"></tbody></table>
    </div>
    <div class="grid md:grid-cols-2 gap-4">
        <div class="card card-b space-y-3">
            <div><label class="label">Genel (fatura altı) iskonto</label>
                <div class="flex gap-2"><select name="general_discount_type" class="input w-auto" data-recalc><option value="pct">%</option><option value="amount">TL</option></select>
                    <input name="general_discount_value" class="input" inputmode="decimal" value="{{ old('general_discount_value', 0) }}" data-recalc></div></div>
            <div><label class="label">Not</label><textarea name="note" class="input" rows="2">{{ old('note') }}</textarea></div>
        </div>
        <div class="card card-b text-sm space-y-1.5" id="summary"></div>
    </div>
    <div class="flex items-center gap-3"><button class="btn-primary">Siparişi kaydet</button>
        <span class="text-xs text-stone-500">Ön izleme tutarları bilgi amaçlıdır; kesin hesap sunucuda yapılır. Risk limiti aşılırsa sipariş patron onayına düşer.</span></div>
</form>
@endsection
