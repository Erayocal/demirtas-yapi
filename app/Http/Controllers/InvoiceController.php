<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Services\EInvoice\UblTrBuilder;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        return view('invoices.index', ['invoices' => Invoice::with('account')->latest('id')->paginate(50)]);
    }

    public function show(Invoice $invoice)
    {
        return view('invoices.show', ['invoice' => $invoice->load('account', 'lines.product')]);
    }

    /** GİB UBL-TR 1.2 e-Fatura XML'i indir (entegratöre gönderim kapsam dışı). */
    public function ubl(Invoice $invoice, UblTrBuilder $builder)
    {
        return response($builder->build($invoice), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$invoice->number}.xml\"",
        ]);
    }
}
