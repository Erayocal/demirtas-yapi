<?php

namespace App\Http\Controllers;

use App\Domain\Support\Money;
use App\Domain\Support\TaxId;
use App\Models\Account;
use App\Models\User;
use App\Services\ReceivablesService;
use App\Services\RiskService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function index(Request $request)
    {
        $q = Account::visibleTo($request->user())
            ->when($request->string('q')->toString(), fn ($w, $s) => $w->where(fn ($x) => $x->where('name', 'like', "%$s%")->orWhere('code', 'like', "%$s%")->orWhere('tax_id', $s)))
            ->when($request->input('type'), fn ($w, $t) => $w->where('type', $t))
            ->withSum('transactions as balance', DB::raw('debit - credit'))
            ->orderBy('code');
        return view('accounts.index', ['accounts' => $q->paginate(50)->withQueryString()]);
    }

    public function show(Request $request, Account $account, ReceivablesService $rec, RiskService $risk, \App\Services\FxService $fx)
    {
        $this->authorizeView($request, $account);
        $from = $request->input('from', now()->startOfYear()->subYear()->toDateString());
        $to = $request->input('to', now()->toDateString());
        return view('accounts.show', [
            'account' => $account,
            'statement' => $rec->statement($account, $from, $to),
            'from' => $from, 'to' => $to,
            'exposure' => $account->type === 'customer' ? $risk->exposure($account) : null,
            'orders' => $account->orders()->latest()->limit(10)->get(),
            'valuation' => $account->currency !== 'TRY' ? $fx->valuation($account, now()->toDateString()) : null,
        ]);
    }

    public function statementPdf(Request $request, Account $account, ReceivablesService $rec)
    {
        $from = $request->input('from', now()->startOfYear()->subYear()->toDateString());
        $to = $request->input('to', now()->toDateString());
        $pdf = Pdf::loadView('accounts.statement_pdf', [
            'account' => $account, 'statement' => $rec->statement($account, $from, $to), 'from' => $from, 'to' => $to,
        ])->setPaper('a4');
        return $pdf->download("ekstre-{$account->code}-{$to}.pdf");
    }

    public function create()
    {
        return view('accounts.form', ['account' => new Account(['type' => 'customer']), 'salespeople' => User::where('role', 'satisci')->get()]);
    }

    public function store(Request $request)
    {
        $account = Account::create($this->validated($request));
        return redirect()->route('accounts.show', $account)->with('ok', 'Cari oluşturuldu.');
    }

    public function edit(Account $account)
    {
        return view('accounts.form', ['account' => $account, 'salespeople' => User::where('role', 'satisci')->get()]);
    }

    public function update(Request $request, Account $account)
    {
        $account->update($this->validated($request, $account));
        return redirect()->route('accounts.show', $account)->with('ok', 'Cari güncellendi.');
    }

    private function validated(Request $request, ?Account $account = null): array
    {
        $d = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('accounts')->ignore($account)],
            'type' => ['required', Rule::in(['customer', 'supplier'])],
            'name' => ['required', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', function ($attr, $v, $fail) {
                if ($v && !TaxId::isValidVkn($v) && !TaxId::isValidTckn($v)) $fail('Geçersiz VKN/TCKN (kontrol hanesi tutmuyor).');
            }],
            'tax_office' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email'],
            'city' => ['nullable', 'string', 'max:50'],
            'district' => ['nullable', 'string', 'max:50'],
            'currency' => ['required', Rule::in(['TRY', 'EUR'])],
            'risk_limit' => ['nullable', 'numeric', 'min:0'],
            'payment_term_days' => ['required', 'integer', 'min:0', 'max:365'],
            'salesperson_id' => ['nullable', Rule::exists('users', 'id')->where('role', 'satisci')],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $d['tax_id_type'] = $d['tax_id'] ? (strlen($d['tax_id']) === 11 ? 'TCKN' : 'VKN') : null;
        $d['risk_limit'] = $d['risk_limit'] !== null ? Money::toKurus($d['risk_limit']) : null;
        foreach (['risk_unlimited', 'cash_only', 'sales_blocked', 'is_active'] as $flag) $d[$flag] = $request->boolean($flag);
        return $d;
    }

    private function authorizeView(Request $request, Account $account): void
    {
        $u = $request->user();
        abort_if($u->role === 'satisci' && $account->salesperson_id !== $u->id, 403);
    }
}
