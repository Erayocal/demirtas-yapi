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
            'account' => Db::find('accounts', (int) $invoice['account_id']),
            'lines' => Db::all('SELECT l.*, p.code AS product_code, p.name AS product_name FROM invoice_lines l
                JOIN products p ON p.id = l.product_id WHERE l.invoice_id = ? ORDER BY l.id', [(int) $invoice['id']]),
        ]);
    }

    /** UBL-TR 1.2 e-Fatura XML'i (GİB şemasına göre doğrulanır: tests/Feature/UblTrTest.php) */
    public function ubl(Request $r): Response
    {
        $invoice = Db::find('invoices', (int) $r->param('id')) ?? throw new HttpException(404);
        return Response::download((new UblTrBuilder())->build($invoice), "{$invoice['number']}.xml", 'application/xml; charset=utf-8');
    }
}
