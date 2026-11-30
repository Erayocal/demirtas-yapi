<?php

namespace App\Controllers;

use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;

final class AuditController
{
    public function index(Request $r): Response
    {
        $sql = 'SELECT l.*, u.name AS user_name FROM audit_logs l LEFT JOIN users u ON u.id = l.user_id WHERE 1 = 1';
        $p = [];
        if ($u = (int) $r->input('kullanici', 0)) { $sql .= ' AND l.user_id = ?'; $p[] = $u; }
        if (($e = (string) $r->input('islem', '')) !== '') { $sql .= ' AND l.event = ?'; $p[] = $e; }
        return View::page('audit/index', ['logs' => Paginator::query($sql . ' ORDER BY l.id DESC', $p)]);
    }
}
