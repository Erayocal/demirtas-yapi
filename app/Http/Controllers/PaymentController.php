<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Payment;
use App\Services\SalesService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function create(Request $request)
    {
        return view('payments.create', ['accounts' => Account::customers()->orderBy('name')->get(['id', 'code', 'name']), 'selected' => $request->input('cari')]);
    }

    public function store(Request $request, SalesService $sales)
    {
        $d = $request->validate([
            'account_id' => ['required', 'exists:accounts,id'], 'method' => ['required', Rule::in(array_keys(Payment::METHODS))],
            'amount' => ['required', 'regex:/^\d+([.,]\d{1,2})?$/'], 'date' => ['required', 'date'],
            'cheque_due_date' => ['required_if:method,cheque', 'nullable', 'date', 'after_or_equal:date'],
            'cheque_bank' => ['nullable', 'string', 'max:100'], 'cheque_number' => ['required_if:method,cheque', 'nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
        $d['amount'] = str_replace(',', '.', $d['amount']);
        $p = $sales->receivePayment(Account::findOrFail($d['account_id']), $d, $request->user());
        return redirect()->route('accounts.show', $p->account_id)->with('ok', "Tahsilat {$p->number} kaydedildi.");
    }

    public function cheques(Request $request)
    {
        $cheques = Payment::with('account')->where('method', 'cheque')
            ->when($request->input('durum', 'portfolio'), fn ($q, $s) => $s === 'hepsi' ? $q : $q->where('cheque_status', $s))
            ->orderBy('cheque_due_date')->paginate(50)->withQueryString();
        return view('payments.cheques', ['cheques' => $cheques]);
    }

    public function settle(Request $request, Payment $payment, SalesService $sales)
    {
        $sales->settleCheque($payment, $request->input('sonuc') === 'tahsil', $request->user());
        return back()->with('ok', 'Çek durumu güncellendi.');
    }
}
