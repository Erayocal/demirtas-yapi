<?php

namespace App\Controllers;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\ImportReportExporter;
use App\Services\LegacyImportService;

/** Eski kayıt aktarım raporu: ekranda filtrelenebilir liste + Excel indirme. */
final class ImportController
{
    public function index(Request $r): Response
    {
        $run = Db::one('SELECT * FROM import_runs ORDER BY id DESC LIMIT 1');
        $rows = null;
        $f = ['sayfa' => (string) $r->input('sayfa', ''), 'durum' => (string) $r->input('durum', ''), 'uyarili' => (bool) $r->input('uyarili')];
        if ($run) {
            $sql = 'SELECT * FROM import_row_results WHERE import_run_id = ?';
            $p = [(int) $run['id']];
            if ($f['sayfa'] !== '') { $sql .= ' AND sheet = ?'; $p[] = $f['sayfa']; }
            if ($f['durum'] !== '') { $sql .= ' AND status = ?'; $p[] = $f['durum']; }
            if ($f['uyarili']) $sql .= ' AND warnings IS NOT NULL';
            $rows = Paginator::query($sql . ' ORDER BY id', $p, 100);
        }
        return View::page('import/index', ['run' => $run, 'summary' => $run ? json_decode($run['summary'], true) : [], 'rows' => $rows,
            'assumptions' => LegacyImportService::ASSUMPTIONS, 'f' => $f]);
    }

    public function download(Request $r): Response
    {
        $run = Db::one('SELECT id FROM import_runs ORDER BY id DESC LIMIT 1') ?? throw new HttpException(404, 'Henüz aktarım yapılmadı');
        $path = tempnam(sys_get_temp_dir(), 'aktarim') . '.xlsx';
        (new ImportReportExporter())->exportRun((int) $run['id'], $path, LegacyImportService::ASSUMPTIONS);
        $body = (string) file_get_contents($path);
        @unlink($path);
        return Response::download($body, 'aktarim_raporu.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
}
