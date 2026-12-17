<?php

namespace App\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\EInvoice\UblTrBuilder;

final class InvoiceController
{
    public function index(Request $r): Response
    {
        return View::page('invoices/index', ['invoices' => Paginator::query('SELECT i.*, a.name AS account_name FROM invoices i
            JOIN accounts a ON a.id = i.account_id ORDER BY i.id DESC', [])]);
    }

    public function show(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        return View::page('invoices/show', [
            'invoice' => $invoice,
            'original' => $invoice['return_of_id'] ? Db::find('invoices', (int) $invoice['return_of_id']) : null,
            'returns' => Db::all("SELECT id, number, issue_date, grand_total FROM invoices WHERE return_of_id = ? ORDER BY id", [(int) $invoice['id']]),
            'account' => Db::find('accounts', (int) $invoice['account_id']),
            'lines' => Db::all('SELECT l.*, p.code AS product_code, p.name AS product_name FROM invoice_lines l
                JOIN products p ON p.id = l.product_id WHERE l.invoice_id = ? ORDER BY l.id', [(int) $invoice['id']]),
        ]);
    }

    public function returnForm(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        if ($invoice['direction'] !== 'sales') throw new HttpException(404);
        $lines = Db::all('SELECT l.*, p.code AS product_code, p.name AS product_name,
            (SELECT COALESCE(SUM(r.qty), 0) FROM invoice_lines r WHERE r.return_of_line_id = l.id) AS returned_qty
            FROM invoice_lines l JOIN products p ON p.id = l.product_id WHERE l.invoice_id = ? ORDER BY l.id', [(int) $invoice['id']]);
        return View::page('invoices/return', ['invoice' => $invoice, 'lines' => $lines, 'warehouses' => ProductController::warehouses(),
            'account' => Db::find('accounts', (int) $invoice['account_id'])]);
    }

    public function storeReturn(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        $d = \App\Core\Validator::validate($r->body, ['qty' => 'required|array', 'warehouse_id' => 'required|integer', 'reason' => 'required|string|max:255',
            'document_type' => 'required|in:invoice,expense_slip', 'document_no' => 'nullable|string|max:50'],
            ['qty' => 'İade miktarı', 'warehouse_id' => 'Depo', 'reason' => 'İade gerekçesi', 'document_type' => 'İade belgesi', 'document_no' => 'İade faturası no']);
        ProductController::assertWarehouse($d['warehouse_id']);
        $qty = array_filter($d['qty'], fn ($q) => $q !== null && trim((string) $q) !== '');
        foreach ($qty as $q) ProductController::assertQty(trim((string) $q));
        $ret = (new \App\Services\SalesService())->returnInvoice($invoice, $qty, $d['warehouse_id'], \App\Core\Auth::user(), $d['reason'],
            $d['document_type'], $d['document_no']);
        return Response::redirect(route('invoices.show', $ret))->with('ok', "İade {$ret['number']} kaydedildi: stok geri alındı, cari alacaklandı.");
    }

    /** Mükellef olmayan kişiden iade: satıcının düzenlediği gider pusulası (yazdırılıp iade edene imzalatılır) */
    public function expenseSlip(Request $r): Response
    {
        $ret = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        if ($ret['direction'] !== 'return' || $ret['return_document_type'] !== 'expense_slip') throw new HttpException(404);
        $html = View::render('invoices/expense_slip_pdf', [
            'ret' => $ret, 'original' => Db::find('invoices', (int) $ret['return_of_id']), 'account' => Db::find('accounts', (int) $ret['account_id']),
            'lines' => Db::all('SELECT l.*, p.code AS product_code, p.name AS product_name FROM invoice_lines l JOIN products p ON p.id = l.product_id
                WHERE l.invoice_id = ? ORDER BY l.id', [(int) $ret['id']]),
        ], null);
        $pdf = new \Dompdf\Dompdf(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false]);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        return Response::download($pdf->output(), "gider-pusulasi-{$ret['return_document_no']}.pdf", 'application/pdf');
    }

    /** UBL-TR 1.2 e-Fatura XML'i (GİB şemasına göre doğrulanır: tests/Feature/UblTrTest.php) */
    public function ubl(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        // Satış faturası ve tedarikçiye iade faturamız (İADE tipi) XML üretir. Müşteri iadesinin faturasını müşteri düzenler; alış faturası tedarikçinindir.
        if (!in_array($invoice['direction'], ['sales', 'p_return'], true)) throw new HttpException(404);
        return Response::download((new UblTrBuilder())->build($invoice), "{$invoice['number']}.xml", 'application/xml; charset=utf-8');
    }
}
