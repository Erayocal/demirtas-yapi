<?php

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\DashboardService;
use App\Services\ReceivablesService;

final class DashboardController
{
    public function index(Request $r): Response
    {
        $today = (string) $r->input('tarih', date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $today)) $today = date('Y-m-d');
        $dash = new DashboardService();
        $aging = (new ReceivablesService())->agingReport($today);
        $overdueRows = array_values(array_filter($aging['rows'], fn ($row) => $row['total'] - $row['buckets']['not_due'] > 0));
        return View::page('dashboard', [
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
