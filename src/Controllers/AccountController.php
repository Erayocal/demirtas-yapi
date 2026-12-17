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
use App\Domain\Support\Money;
use App\Domain\Support\TaxId;
use App\Models\Account;
use App\Services\FxService;
use App\Services\ReceivablesService;
use App\Services\RiskService;
use Dompdf\Dompdf;

final class AccountController
{
    public function index(Request $r): Response
    {
        $user = Auth::user();
        [$vis, $vp] = Account::visibleSql($user);
        $sql = "SELECT a.*, u.name AS salesperson_name,
                (SELECT COALESCE(SUM(t.debit - t.credit), 0) FROM account_transactions t WHERE t.account_id = a.id) AS balance
            FROM accounts a LEFT JOIN users u ON u.id = a.salesperson_id WHERE a.deleted_at IS NULL$vis";
        $p = $vp;
        $q = trim((string) $r->input('q', ''));
        if ($q !== '') {
            $sql .= ' AND (a.name LIKE ? OR a.code LIKE ? OR a.tax_id = ?)';
            array_push($p, "%$q%", "%$q%", $q);
        }
        $type = (string) $r->input('type', '');
        if (in_array($type, ['customer', 'supplier'], true)) { $sql .= ' AND a.type = ?'; $p[] = $type; }
        return View::page('accounts/index', ['accounts' => Paginator::query($sql . ' ORDER BY a.code', $p), 'q' => $q, 'type' => $type]);
    }

    public function show(Request $r): Response
    {
        $account = Account::findVisible((int) $r->param('id'), Auth::user());
        $account['salesperson_name'] = $account['salesperson_id']
            ? Db::value('SELECT name FROM users WHERE id = ?', [(int) $account['salesperson_id']]) : null;
        [$from, $to] = $this->period($r);
        $id = (int) $account['id'];
        return View::page('accounts/show', [
            'account' => $account,
            'balance' => Account::balance($id),
            'fxBalance' => $account['currency'] !== 'TRY' ? Account::fxBalance($account) : 0,
            'statement' => (new ReceivablesService())->statement($account, $from, $to),
            'from' => $from, 'to' => $to,
            'exposure' => $account['type'] === 'customer' ? (new RiskService())->exposure($account) : null,
            'orders' => Db::all('SELECT id, number, status, total FROM orders WHERE account_id = ? ORDER BY id DESC LIMIT 10', [$id]),
            'valuation' => $account['currency'] !== 'TRY' ? (new FxService())->valuation($account, date('Y-m-d')) : null,
        ]);
    }

    public function statementPdf(Request $r): Response
    {
        $account = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        [$from, $to] = $this->period($r);
        return Response::download($this->statementPdfBytes($account, $from, $to), "ekstre-{$account['code']}-$to.pdf", 'application/pdf');
    }

    /** Ekstreyi PDF eki olarak carinin e-postasına (veya girilen adrese) gönderir; işlem kaydına yazılır. */
    public function sendStatement(Request $r): Response
    {
        $account = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        [$from, $to] = $this->period($r);
        $email = trim((string) $r->input('email', '')) ?: (string) $account['email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ValidationException(['email' => 'Geçerli bir e-posta adresi girin (cari kartında e-posta yok).']);
        if (!\App\Core\Mailer::configured()) throw new \App\Services\SalesException('E-posta gönderimi yapılandırılmamış (MAIL_* ayarları). Ekstreyi PDF olarak indirip gönderebilirsiniz.');
        $balance = (new ReceivablesService())->statement($account, $from, $to)['closing'];
        try {
            \App\Core\Mailer::send($email, "Cari hesap ekstresi · {$account['name']}",
                '<p>Sayın ' . e($account['name']) . ',</p><p>' . e(\App\Support\Fmt::date($from)) . ' – ' . e(\App\Support\Fmt::date($to))
                . ' dönemine ait cari hesap ekstreniz ektedir. Dönem sonu bakiyesi: <b>' . e(\App\Support\Fmt::balance($balance)) . '</b>.</p>'
                . '<p>Mutabık değilseniz lütfen bu e-postayı yanıtlayın.</p><p>' . e(\App\Support\Company::get('name')) . '</p>',
                [['name' => "ekstre-{$account['code']}-$to.pdf", 'content' => $this->statementPdfBytes($account, $from, $to), 'type' => 'application/pdf']]);
        } catch (\RuntimeException $e) {
            throw new \App\Services\SalesException($e->getMessage());
        }
        \App\Core\Audit::record('statement_sent', 'accounts', (int) $account['id'], null, ['e-posta' => $email, 'dönem' => "$from / $to"]);
        return Response::back()->with('ok', "Ekstre $email adresine gönderildi.");
    }

    private function statementPdfBytes(array $account, string $from, string $to): string
    {
        $html = View::render('accounts/statement_pdf', [
            'account' => $account, 'statement' => (new ReceivablesService())->statement($account, $from, $to), 'from' => $from, 'to' => $to,
        ], null);
        $pdf = new Dompdf(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        return (string) $pdf->output();
    }

    public function create(Request $r): Response
    {
        return View::page('accounts/form', ['account' => ['type' => 'customer'] + Account::DEFAULTS, 'salespeople' => $this->salespeople()]);
    }

    public function store(Request $r): Response
    {
        $id = Db::insert('accounts', $this->validated($r) + Account::DEFAULTS);
        return Response::redirect(route('accounts.show', $id))->with('ok', 'Cari oluşturuldu.');
    }

    public function edit(Request $r): Response
    {
        $account = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        return View::page('accounts/form', ['account' => $account, 'salespeople' => $this->salespeople()]);
    }

    public function update(Request $r): Response
    {
        $account = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        Db::update('accounts', (int) $account['id'], $this->validated($r, (int) $account['id']));
        return Response::redirect(route('accounts.show', $account))->with('ok', 'Cari güncellendi.');
    }

    private function validated(Request $r, ?int $ignoreId = null): array
    {
        $d = Validator::validate($r->body, [
            'code' => 'required|string|max:20',
            'type' => 'required|in:customer,supplier',
            'name' => 'required|string|max:255',
            'tax_id' => 'nullable|string|max:11',
            'tax_office' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:20',
            'email' => 'nullable|email',
            'city' => 'nullable|string|max:50',
            'district' => 'nullable|string|max:50',
            'currency' => 'required|in:TRY,EUR',
            'risk_limit' => 'nullable|numeric|min:0',
            'payment_term_days' => 'required|integer|min:0|max:365',
            'salesperson_id' => 'nullable|integer',
            'note' => 'nullable|string|max:1000',
        ], ['code' => 'Cari kodu', 'name' => 'Ünvan', 'tax_id' => 'VKN/TCKN', 'payment_term_days' => 'Vade', 'risk_limit' => 'Risk limiti']);

        $errors = [];
        if (Db::value('SELECT id FROM accounts WHERE code = ? AND id <> ?', [$d['code'], $ignoreId ?? 0])) {
            $errors['code'] = 'Bu cari kodu zaten kullanılıyor.';
        }
        if ($d['tax_id'] && !TaxId::isValidVkn($d['tax_id']) && !TaxId::isValidTckn($d['tax_id'])) {
            $errors['tax_id'] = 'Geçersiz VKN/TCKN (kontrol hanesi tutmuyor).';
        }
        if ($d['salesperson_id'] && !Db::value("SELECT id FROM users WHERE id = ? AND role = 'satisci'", [$d['salesperson_id']])) {
            $errors['salesperson_id'] = 'Geçersiz satışçı.';
        }
        if ($d['risk_limit'] !== null && (float) $d['risk_limit'] > 1_000_000_000) $errors['risk_limit'] = 'Risk limiti çok büyük.';
        if ($d['currency'] === 'EUR' && $d['type'] !== 'supplier') $errors['currency'] = 'Dövizli cari yalnızca tedarikçi olabilir (satışlar TL).';
        // Hareketi olan carinin türü/dövizi değişirse geçmiş bakiye ve kur farkı hesapları bozulur
        if ($ignoreId && ($old = Db::find('accounts', $ignoreId)) && ($old['type'] !== $d['type'] || $old['currency'] !== $d['currency'])
            && Db::value('SELECT id FROM account_transactions WHERE account_id = ? LIMIT 1', [$ignoreId])) {
            $errors[$old['type'] !== $d['type'] ? 'type' : 'currency'] = 'Hareketi olan carinin türü ve dövizi değiştirilemez.';
        }
        if ($errors) throw new ValidationException($errors);

        $d['tax_id_type'] = $d['tax_id'] ? (strlen($d['tax_id']) === 11 ? 'TCKN' : 'VKN') : null;
        $d['risk_limit'] = $d['risk_limit'] !== null ? Money::toKurus($d['risk_limit']) : null;
        foreach (['risk_unlimited', 'cash_only', 'sales_blocked', 'is_active'] as $flag) $d[$flag] = (bool) $r->input($flag);
        return $d;
    }

    private function salespeople(): array
    {
        return Db::all("SELECT id, name FROM users WHERE role = 'satisci' ORDER BY name");
    }

    /** Varsayılan dönem: geçen yılın başından bugüne */
    private function period(Request $r): array
    {
        $from = (string) $r->input('from', (date('Y') - 1) . '-01-01');
        $to = (string) $r->input('to', date('Y-m-d'));
        foreach ([$from, $to] as $d) if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d)) throw new HttpException(404);
        if ($from > $to) throw new HttpException(404);
        return [$from, $to];
    }
}
