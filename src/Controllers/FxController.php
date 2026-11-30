<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Models\Account;
use App\Services\ExchangeRateService;
use App\Services\FxService;
use App\Support\Company;
use App\Support\Fmt;

final class FxController
{
    public function purchase(Request $r): Response
    {
        $account = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = $this->validated($r, ['document_no' => 'required|string|max:30']);
        $t = (new FxService())->purchaseInvoice($account, $d['amount'], $d['date'], $d['document_no'], Auth::user());
        return Response::back()->with('ok', "Alış faturası işlendi: TCMB kuru {$t['fx_rate']}, TL karşılığı " . Fmt::tl((int) $t['credit']) . ' ₺');
    }

    public function payment(Request $r): Response
    {
        $account = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = $this->validated($r, ['method' => 'required|in:cash,transfer']);
        $res = (new FxService())->payment($account, $d['amount'], $d['date'], $d['method'], Auth::user());
        $diff = $res['fx_difference'];
        return Response::back()->with('ok', "Ödeme {$res['payment']['number']} kaydedildi (kur {$res['payment']['fx_rate']}). "
            . ($diff === 0 ? 'Kur farkı oluşmadı.' : ($diff > 0 ? 'Kur farkı gideri ' : 'Kur farkı geliri ') . Fmt::tl(abs($diff)) . ' ₺ otomatik işlendi.'));
    }

    private function validated(Request $r, array $extra): array
    {
        $d = Validator::validate($r->body, ['amount' => 'required|string', 'date' => 'required|date'] + $extra,
            ['amount' => 'Tutar', 'date' => 'Tarih', 'document_no' => 'Fatura no', 'method' => 'Ödeme şekli']);
        if (!preg_match('/^\d+([.,]\d{1,2})?$/', $d['amount'])) throw new ValidationException(['amount' => 'Tutar geçersiz (en fazla 2 ondalık).']);
        if ($d['date'] > date('Y-m-d')) throw new ValidationException(['date' => 'Tarih bugünden sonra olamaz (o günün kuru henüz yok).']);
        $d['amount'] = str_replace(',', '.', $d['amount']);
        return $d;
    }

    /** TCMB'ye ulaşılamadığında yetkili kişi o günün resmi TCMB kurunu elle girer (kaynak: MANUEL, işlem kaydına yazılır). */
    public function manualRate(Request $r): Response
    {
        $d = Validator::validate($r->body, ['date' => 'required|date', 'buying' => 'required|string', 'selling' => 'required|string'],
            ['date' => 'Tarih', 'buying' => 'Döviz alış', 'selling' => 'Döviz satış']);
        foreach (['buying', 'selling'] as $k) {
            $d[$k] = str_replace(',', '.', $d[$k]);
            if (!preg_match('/^\d{1,4}(\.\d{1,6})?$/', $d[$k]) || (float) $d[$k] <= 0) throw new ValidationException([$k => 'Kur geçersiz (ör. 50,3765).']);
        }
        if ($d['date'] > date('Y-m-d')) throw new ValidationException(['date' => 'İleri tarihli kur girilemez.']);
        if ((float) $d['buying'] > (float) $d['selling']) throw new ValidationException(['selling' => 'Satış kuru alış kurundan küçük olamaz.']);
        $old = Db::one("SELECT * FROM exchange_rates WHERE date = ? AND currency = 'EUR'", [$d['date']]);
        Db::upsert('exchange_rates', ['date' => $d['date'], 'currency' => 'EUR', 'buying' => $d['buying'], 'selling' => $d['selling'],
            'source' => 'MANUEL', 'created_at' => Db::now(), 'updated_at' => Db::now()], ['buying', 'selling', 'source', 'updated_at']);
        \App\Core\Audit::record('fx_rate_manual', 'exchange_rates', null, $old, ['date' => $d['date'], 'currency' => 'EUR', 'buying' => $d['buying'], 'selling' => $d['selling']]);
        return Response::back()->with('ok', 'EUR kuru ' . Fmt::date($d['date']) . ' için elle kaydedildi (kaynak: MANUEL).');
    }

    /** TCMB kurları: önbellekteki son kurlar + bugünü çek. */
    public function rates(Request $r): Response
    {
        $rates = new ExchangeRateService();
        if ($r->method === 'POST') {
            $l = $rates->latest('EUR');
            return Response::back()->with($l ? 'ok' : 'error', $l
                ? 'TCMB EUR kuru: ' . rtrim(rtrim($l['rate'], '0'), '.') . ' (' . Fmt::date($l['date']) . ' tarihli son yayımlanan kur)'
                : 'TCMB servisine şu an ulaşılamadı.');
        }
        return View::page('fx/rates', [
            'rates' => Db::all("SELECT * FROM exchange_rates WHERE currency IN ('EUR', 'USD') ORDER BY date DESC, currency LIMIT 60"),
            'fxAccounts' => Db::all("SELECT * FROM accounts WHERE currency <> 'TRY' AND deleted_at IS NULL ORDER BY name"),
            'type' => Company::get('fx_rate_type'),
        ]);
    }
}
