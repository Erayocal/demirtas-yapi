@extends('layouts.app')
@section('title', $account->exists ? 'Cari düzenle' : 'Yeni cari')
@section('content')
<form method="POST" action="{{ $account->exists ? route('accounts.update', $account) : route('accounts.store') }}" class="card card-b grid md:grid-cols-3 gap-4 max-w-5xl">
    @csrf @if($account->exists) @method('PUT') @endif
    <div><label class="label">Cari kodu</label><input name="code" class="input" required value="{{ old('code', $account->code) }}" placeholder="120.01.xxx"></div>
    <div><label class="label">Tip</label><select name="type" class="input"><option value="customer" @selected(old('type', $account->type)==='customer')>Müşteri</option><option value="supplier" @selected(old('type', $account->type)==='supplier')>Tedarikçi</option></select></div>
    <div><label class="label">Döviz</label><select name="currency" class="input"><option @selected(old('currency', $account->currency)==='TRY')>TRY</option><option @selected(old('currency', $account->currency)==='EUR')>EUR</option></select></div>
    <div class="md:col-span-2"><label class="label">Ünvan</label><input name="name" class="input" required value="{{ old('name', $account->name) }}"></div>
    <div><label class="label">VKN / TCKN</label><input name="tax_id" class="input" value="{{ old('tax_id', $account->tax_id) }}" inputmode="numeric"></div>
    <div><label class="label">Vergi dairesi</label><input name="tax_office" class="input" value="{{ old('tax_office', $account->tax_office) }}"></div>
    <div><label class="label">Telefon</label><input name="phone" class="input" value="{{ old('phone', $account->phone) }}"></div>
    <div><label class="label">E-posta</label><input name="email" type="email" class="input" value="{{ old('email', $account->email) }}"></div>
    <div><label class="label">İl</label><input name="city" class="input" value="{{ old('city', $account->city) }}"></div>
    <div><label class="label">İlçe</label><input name="district" class="input" value="{{ old('district', $account->district) }}"></div>
    <div><label class="label">Satışçı</label><select name="salesperson_id" class="input"><option value="">—</option>@foreach($salespeople as $s)<option value="{{ $s->id }}" @selected(old('salesperson_id', $account->salesperson_id)==$s->id)>{{ $s->name }}</option>@endforeach</select></div>
    <div><label class="label">Risk limiti (TL)</label><input name="risk_limit" class="input" value="{{ old('risk_limit', $account->risk_limit !== null ? $account->risk_limit / 100 : '') }}" inputmode="decimal"></div>
    <div><label class="label">Vade (gün)</label><input name="payment_term_days" type="number" min="0" class="input" value="{{ old('payment_term_days', $account->payment_term_days ?? 30) }}"></div>
    <div class="flex flex-wrap gap-4 items-end text-sm md:col-span-3">
        @foreach (['risk_unlimited' => 'Limitsiz risk', 'cash_only' => 'Peşin çalış', 'sales_blocked' => 'Satışa bloke', 'is_active' => 'Aktif'] as $f => $l)
            <label class="flex items-center gap-2"><input type="checkbox" name="{{ $f }}" value="1" @checked(old($f, $account->$f ?? ($f === 'is_active')))> {{ $l }}</label>
        @endforeach
    </div>
    <div class="md:col-span-3"><label class="label">Not</label><textarea name="note" class="input" rows="2">{{ old('note', $account->note) }}</textarea></div>
    <div class="md:col-span-3"><button class="btn-primary">Kaydet</button></div>
</form>
@endsection
