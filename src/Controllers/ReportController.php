<?php

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\ReceivablesService;

final class ReportController
{
    public function aging(Request $r): Response
    {
        $asOf = (string) $r->input('tarih', date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf)) $asOf = date('Y-m-d');
        return View::page('reports/aging', ['report' => (new ReceivablesService())->agingReport($asOf), 'asOf' => $asOf,
            'onlyOverdue' => (bool) $r->input('vadesi_gecen')]);
    }
}
