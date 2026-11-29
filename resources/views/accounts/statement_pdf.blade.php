<!DOCTYPE html>
<html lang="tr"><head><meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #1c1917; }
    h1 { font-size: 14pt; margin: 0 0 2px; } .muted { color: #78716c; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th { background: #f5f5f4; text-align: left; font-size: 8pt; padding: 5px; border-bottom: 1px solid #d6d3d1; }
    td { padding: 4px 5px; border-bottom: 1px solid #e7e5e4; }
    .r { text-align: right; white-space: nowrap; } .b { font-weight: bold; }
    .head td { border: none; padding: 0; vertical-align: top; }
</style></head>
<body>
@php use App\Support\Fmt; @endphp
<table class="head"><tr>
    <td><h1>Demirtaş Yapı Market</h1><div class="muted">Merkez Depo · Sivas</div></td>
    <td class="r"><h1>CARİ HESAP EKSTRESİ</h1><div class="muted">{{ Fmt::date($from) }} – {{ Fmt::date($to) }} · Düzenlenme {{ now()->format('d.m.Y H:i') }}</div></td>
</tr></table>
<p style="margin-top:14px"><span class="b">{{ $account->code }} — {{ $account->name }}</span><br>
<span class="muted">{{ $account->tax_id_type ?? 'VKN' }}: {{ $account->tax_id ?? '—' }} · V.D.: {{ $account->tax_office ?? '—' }} · {{ $account->city }}/{{ $account->district }}</span></p>
<table>
    <thead><tr><th>Tarih</th><th>Vade</th><th>Açıklama</th><th class="r">Borç</th><th class="r">Alacak</th><th class="r">Bakiye</th></tr></thead>
    <tbody>
    <tr><td colspan="5">Devir bakiyesi</td><td class="r">{{ Fmt::balance($statement['opening']) }}</td></tr>
    @foreach ($statement['lines'] as $l)
        <tr><td>{{ Fmt::date($l['tx']->date) }}</td><td>{{ Fmt::date($l['tx']->due_date) }}</td><td>{{ $l['tx']->description }}</td>
            <td class="r">{{ $l['tx']->debit ? Fmt::tl($l['tx']->debit) : '' }}</td><td class="r">{{ $l['tx']->credit ? Fmt::tl($l['tx']->credit) : '' }}</td><td class="r">{{ Fmt::balance($l['balance']) }}</td></tr>
    @endforeach
    <tr><td colspan="3" class="b">Dönem toplamı</td>
        <td class="r b">{{ Fmt::tl(array_sum(array_map(fn($l) => $l['tx']->debit, $statement['lines']))) }}</td>
        <td class="r b">{{ Fmt::tl(array_sum(array_map(fn($l) => $l['tx']->credit, $statement['lines']))) }}</td>
        <td class="r b">{{ Fmt::balance($statement['closing']) }}</td></tr>
    </tbody>
</table>
<p class="muted" style="margin-top:14px">(B) firmamıza borçlu, (A) firmamızdan alacaklı bakiyeyi gösterir. Tutarlar TL'dir. Mutabakat için lütfen 15 gün içinde dönüş yapınız.</p>
</body></html>
