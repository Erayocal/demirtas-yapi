<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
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

    public function ubl(Invoice $invoice)
    {
        abort(501, 'UBL-TR çıktısı bir sonraki adımda');
    }
}
