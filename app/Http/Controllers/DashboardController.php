<?php

namespace App\Http\Controllers;

use App\Services\DashboardService;
use App\Services\ReceivablesService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request, DashboardService $dash, ReceivablesService $rec)
    {
        $today = $request->input('tarih', now()->toDateString());
        $aging = $rec->agingReport($today);
        $overdueRows = array_values(array_filter($aging['rows'], fn ($r) => $r['total'] - $r['buckets']['not_due'] > 0));
        return view('dashboard', [
            'today' => $today,
            'daily' => $dash->daily($today),
            'aging' => $aging['totals'],
            'overdueTop' => array_slice($overdueRows, 0, 10),
            'overdueCount' => count($overdueRows),
            'profit' => $dash->profitability(substr($today, 0, 8) . '01', $today),
            'forecast' => $dash->cashForecast($today),
        ]);
    }
}
