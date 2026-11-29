<?php

namespace App\Http\Controllers;

use App\Services\ReceivablesService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function aging(Request $request, ReceivablesService $rec)
    {
        $asOf = $request->input('tarih', now()->toDateString());
        return view('reports.aging', ['report' => $rec->agingReport($asOf), 'asOf' => $asOf, 'onlyOverdue' => $request->boolean('vadesi_gecen')]);
    }
}
