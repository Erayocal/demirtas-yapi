<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;
use App\Models\Account;
use App\Models\Payment;
use App\Services\SalesService;

final class PaymentController
{
    public function create(Request $r): Response
    {
        return View::page('payments/create', ['accounts' => Db::all("SELECT id, code, name FROM accounts WHERE type = 'customer'
            AND deleted_at IS NULL ORDER BY name"), 'selected' => (string) $r->input('cari', '')]);
    }

    public function store(Request $r): Response
    {
        $d = Validator::validate($r->body, [
            'account_id' => 'required|integer', 'method' => 'required|in:' . implode(',', array_keys(Payment::METHODS)),
            'amount' => 'required|string', 'date' => 'required|date',
            'cheque_due_date' => 'nullable|date', 'cheque_bank' => 'nullable|string|max:100', 'cheque_number' => 'nullable|string|max:50',
            'description' => 'nullable|string|max:255',
        ], ['account_id' => 'Cari', 'method' => 'Ödeme türü', 'amount' => 'Tutar', 'date' => 'Tarih', 'cheque_due_date' => 'Çek vadesi', 'cheque_number' => 'Çek no']);
        if (!preg_match('/^\d+([.,]\d{1,2})?$/', $d['amount'])) throw new ValidationException(['amount' => 'Tutar geçersiz (en fazla 2 ondalık).']);
        if ($d['method'] === 'cheque') {
            if (!$d['cheque_due_date']) throw new ValidationException(['cheque_due_date' => 'Çek vadesi zorunludur.']);
            if (!$d['cheque_number']) throw new ValidationException(['cheque_number' => 'Çek no zorunludur.']);
            if ($d['cheque_due_date'] < $d['date']) throw new ValidationException(['cheque_due_date' => 'Çek vadesi tahsilat tarihinden önce olamaz.']);
        }
        $d['amount'] = str_replace(',', '.', $d['amount']);
        $account = Account::find($d['account_id']) ?? throw new ValidationException(['account_id' => 'Cari bulunamadı.']);
        $p = (new SalesService())->receivePayment($account, $d, Auth::user());
        $bal = Account::balance((int) $account['id']);
        $note = $bal < 0 ? ' Cari ' . \App\Support\Fmt::tl(-$bal) . ' TL avans (alacak) bakiyesine geçti; sonraki faturalardan düşülecek.' : '';
        return Response::redirect(route('accounts.show', $p['account_id']))->with('ok', "Tahsilat {$p['number']} kaydedildi." . $note);
    }

    public function cheques(Request $r): Response
    {
        // Müşteri çekleri (portföy) ve tedarikçiye verdiğimiz kendi çeklerimiz ayrı listelenir
        $dir = $r->input('yon') === 'verilen' ? 'out' : 'in';
        $labels = $dir === 'out' ? Payment::GIVEN_CHEQUE_STATUSES : Payment::CHEQUE_STATUSES;
        $status = (string) $r->input('durum', $dir === 'out' ? 'given' : 'portfolio');
        $sql = "SELECT p.*, a.name AS account_name FROM payments p JOIN accounts a ON a.id = p.account_id WHERE p.method = 'cheque' AND p.direction = ?";
        $params = [$dir];
        if ($status !== 'hepsi' && isset($labels[$status])) { $sql .= ' AND p.cheque_status = ?'; $params[] = $status; }
        return View::page('payments/cheques', ['cheques' => Paginator::query($sql . ' ORDER BY p.cheque_due_date, p.id', $params), 'status' => $status,
            'dir' => $dir, 'labels' => $labels,
            'givenDue' => Db::int("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE direction = 'out' AND method = 'cheque' AND cheque_status = 'given'
                AND cheque_due_date <= ?", [date('Y-m-d', strtotime(Db::today() . ' +30 days'))])]);
    }

    public function settle(Request $r): Response
    {
        $payment = Db::find('payments', (int) $r->param('id')) ?? throw new HttpException(404);
        if ($payment['direction'] === 'out') {
            (new \App\Services\PurchaseService())->settleGivenCheque($payment, $r->input('sonuc') === 'odendi', Auth::user());
            return Response::back()->with('ok', 'Çek durumu güncellendi.');
        }
        (new SalesService())->settleCheque($payment, $r->input('sonuc') === 'tahsil', Auth::user());
        return Response::back()->with('ok', 'Çek durumu güncellendi.');
    }
}
