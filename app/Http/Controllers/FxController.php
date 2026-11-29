<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Payment;
use App\Services\ExchangeRateService;
use App\Services\FxService;
use App\Support\Fmt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FxController extends Controller
{
    public function purchase(Request $request, Account $account, FxService $fx)
    {
        $d = $request->validate(['amount' => ['required', 'regex:/^\d+([.,]\d{1,2})?$/'], 'date' => ['required', 'date', 'before_or_equal:today'],
            'document_no' => ['required', 'string', 'max:30']]);
        $t = $fx->purchaseInvoice($account, str_replace(',', '.', $d['amount']), $d['date'], $d['document_no'], $request->user());
        return back()->with('ok', "Alış faturası işlendi: TCMB kuru {$t->fx_rate}, TL karşılığı " . Fmt::tl($t->credit) . ' ₺');
    }

    public function payment(Request $request, Account $account, FxService $fx)
    {
        $d = $request->validate(['amount' => ['required', 'regex:/^\d+([.,]\d{1,2})?$/'], 'date' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', Rule::in(['cash', 'transfer'])]]);
        $r = $fx->payment($account, str_replace(',', '.', $d['amount']), $d['date'], $d['method'], $request->user());
        $diff = $r['fx_difference'];
        return back()->with('ok', "Ödeme {$r['payment']->number} kaydedildi (kur {$r['payment']->fx_rate}). "
            . ($diff === 0 ? 'Kur farkı oluşmadı.' : ($diff > 0 ? 'Kur farkı gideri ' : 'Kur farkı geliri ') . Fmt::tl(abs($diff)) . ' ₺ otomatik işlendi.'));
    }

    /** TCMB kurları: önbellekteki son kurlar + bugünü çek. */
    public function rates(Request $request, ExchangeRateService $rates)
    {
        if ($request->isMethod('post')) {
            $r = $rates->latest('EUR');
            return back()->with($r ? 'ok' : 'error', $r
                ? 'TCMB EUR kuru: ' . rtrim(rtrim($r['rate'], '0'), '.') . ' (' . \App\Support\Fmt::date($r['date']) . ' tarihli son yayımlanan kur)'
                : 'TCMB servisine şu an ulaşılamadı.');
        }
        return view('fx.rates', [
            'rates' => DB::table('exchange_rates')->whereIn('currency', ['EUR', 'USD'])->orderByDesc('date')->orderBy('currency')->limit(60)->get(),
            'fxAccounts' => Account::where('currency', '!=', 'TRY')->orderBy('name')->get(),
            'type' => config('company.fx_rate_type'),
        ]);
    }
}
