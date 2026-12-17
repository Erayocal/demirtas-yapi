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
use App\Services\PurchaseService;
use App\Support\Fmt;

/** TL alış faturası ve tedarikçiye ödeme ekranları (EUR tedarikçi: FxController) */
final class PurchaseController
{
    public function index(Request $r): Response
    {
        return View::page('purchases/index', ['invoices' => Paginator::query("SELECT i.*, a.name AS account_name FROM invoices i
            JOIN accounts a ON a.id = i.account_id WHERE i.direction = 'purchase' ORDER BY i.issue_date DESC, i.id DESC", [])]);
    }

    public function create(Request $r): Response
    {
        return View::page('purchases/create', [
            'suppliers' => Db::all("SELECT id, code, name FROM accounts WHERE type = 'supplier' AND currency = 'TRY' AND deleted_at IS NULL AND is_active = 1 ORDER BY name"),
            'products' => Db::all('SELECT id, code, name, unit FROM products WHERE deleted_at IS NULL ORDER BY code'),
            'units' => Db::all('SELECT product_id, unit FROM product_units ORDER BY id'),
            'warehouses' => ProductController::warehouses(), 'selected' => (string) $r->input('cari', ''),
        ]);
    }

    public function store(Request $r): Response
    {
        $d = Validator::validate($r->body, [
            'account_id' => 'required|integer', 'document_no' => 'required|string|max:50', 'date' => 'required|date',
            'warehouse_id' => 'nullable|integer', 'lines' => 'required|array', 'general_discount_type' => 'nullable|in:pct,amount',
            'general_discount_value' => 'nullable|string|max:20',
        ], ['account_id' => 'Tedarikçi', 'document_no' => 'Fatura no', 'date' => 'Fatura tarihi', 'lines' => 'Fatura satırları']);
        $supplier = Account::find($d['account_id']) ?? throw new ValidationException(['account_id' => 'Tedarikçi bulunamadı.']);
        $lines = [];
        foreach ($d['lines'] as $l) {
            if (!is_array($l)) continue;
            $code = trim((string) ($l['product'] ?? ''));
            if ($code === '' && trim((string) ($l['qty'] ?? '')) === '') continue;      // boş satır
            // "KOD · Ad" biçiminde seçilir; yalnızca kod da kabul edilir
            $code = trim(explode('·', $code)[0]);
            $pid = (int) Db::value('SELECT id FROM products WHERE code = ? AND deleted_at IS NULL', [mb_strtoupper($code)]);
            if (!$pid) throw new ValidationException(['lines' => "Ürün bulunamadı: $code"]);
            $lines[] = ['product_id' => $pid, 'unit' => (string) ($l['unit'] ?? ''), 'qty' => (string) ($l['qty'] ?? ''),
                'unit_price' => (string) ($l['unit_price'] ?? ''), 'discount_pct' => trim((string) ($l['discount_pct'] ?? '')) ?: '0'];
        }
        if (!$lines) throw new ValidationException(['lines' => 'En az bir satır girin.']);
        $wh = $d['warehouse_id'] ? (int) $d['warehouse_id'] : null;
        $gv = trim((string) ($d['general_discount_value'] ?? ''));
        $general = $d['general_discount_type'] && $gv !== '' && (float) str_replace(',', '.', $gv) > 0
            ? ['type' => $d['general_discount_type'], 'value' => str_replace(',', '.', $gv)] : null;
        $inv = (new PurchaseService())->createInvoice($supplier, $lines, $d['document_no'], $d['date'], $wh, Auth::user(), $general);
        return Response::redirect(route('invoices.show', $inv))->with('ok', "Alış faturası işlendi: tedarikçi " . Fmt::tl((int) $inv['grand_total'])
            . ' TL alacaklandı' . ($wh ? ', mal stoğa girdi.' : '. Stok değişmedi (mal kabulde alınmış kabul edildi).'));
    }

    public function returnForm(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        if ($invoice['direction'] !== 'purchase') throw new HttpException(404);
        $lines = Db::all('SELECT l.*, p.code AS product_code, p.name AS product_name,
            (SELECT COALESCE(SUM(r.qty), 0) FROM invoice_lines r WHERE r.return_of_line_id = l.id) AS returned_qty
            FROM invoice_lines l JOIN products p ON p.id = l.product_id WHERE l.invoice_id = ? ORDER BY l.id', [(int) $invoice['id']]);
        return View::page('purchases/return', ['invoice' => $invoice, 'lines' => $lines, 'warehouses' => ProductController::warehouses(),
            'account' => Db::find('accounts', (int) $invoice['account_id'])]);
    }

    public function storeReturn(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        $d = Validator::validate($r->body, ['qty' => 'required|array', 'warehouse_id' => 'required|integer', 'reason' => 'required|string|max:255'],
            ['qty' => 'İade miktarı', 'warehouse_id' => 'Depo', 'reason' => 'İade gerekçesi']);
        ProductController::assertWarehouse($d['warehouse_id']);
        $qty = array_filter($d['qty'], fn ($q) => $q !== null && !is_array($q) && trim((string) $q) !== '');
        $ret = (new PurchaseService())->returnToSupplier($invoice, $qty, $d['warehouse_id'], Auth::user(), $d['reason']);
        return Response::redirect(route('invoices.show', $ret))->with('ok', "İade faturası {$ret['number']} kaydedildi: stok düştü, tedarikçi borcumuz " . Fmt::tl((int) $ret['grand_total']) . ' TL azaldı.');
    }

    public function pay(Request $r): Response
    {
        $supplier = Account::find((int) $r->param('id')) ?? throw new HttpException(404);
        $d = Validator::validate($r->body, ['amount' => 'required|string|max:20', 'date' => 'required|date', 'method' => 'required|string|max:10',
            'description' => 'nullable|string|max:255', 'cheque_due_date' => 'nullable|string|max:10', 'cheque_bank' => 'nullable|string|max:100',
            'cheque_number' => 'nullable|string|max:50'], ['amount' => 'Tutar', 'date' => 'Tarih', 'method' => 'Ödeme şekli']);
        $p = (new PurchaseService())->pay($supplier, $d['amount'], $d['date'], $d['method'], Auth::user(), $d['description'],
            ['due_date' => $d['cheque_due_date'], 'bank' => $d['cheque_bank'], 'number' => $d['cheque_number']]);
        $bal = Account::balance((int) $supplier['id']);
        $note = $bal > 0 ? ' Tedarikçiye ' . Fmt::tl($bal) . ' TL avans (fazla ödeme) verilmiş durumda.' : '';
        return Response::back()->with('ok', "Ödeme {$p['number']} kaydedildi." . $note);
    }
}
