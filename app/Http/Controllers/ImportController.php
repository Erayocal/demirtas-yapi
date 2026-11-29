<?php

namespace App\Http\Controllers;

use App\Console\Commands\ImportLegacyData;
use App\Services\ImportReportExporter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Eski kayıt aktarım raporu: ekranda filtrelenebilir liste + Excel indirme. */
class ImportController extends Controller
{
    public function index(Request $request)
    {
        $run = DB::table('import_runs')->latest('id')->first();
        $rows = $run ? DB::table('import_row_results')->where('import_run_id', $run->id)
            ->when($request->input('sayfa'), fn ($q, $s) => $q->where('sheet', $s))
            ->when($request->input('durum'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('uyarili'), fn ($q) => $q->whereNotNull('warnings'))
            ->orderBy('id')->paginate(100)->withQueryString() : null;
        return view('import.index', ['run' => $run, 'summary' => $run ? json_decode($run->summary, true) : [], 'rows' => $rows,
            'assumptions' => ImportLegacyData::ASSUMPTIONS]);
    }

    public function download(ImportReportExporter $exporter)
    {
        $run = DB::table('import_runs')->latest('id')->first() ?? abort(404, 'Henüz aktarım yapılmadı');
        $path = tempnam(sys_get_temp_dir(), 'aktarim') . '.xlsx';
        $exporter->exportRun($run->id, $path, ImportLegacyData::ASSUMPTIONS);
        return response()->download($path, 'aktarim_raporu.xlsx')->deleteFileAfterSend();
    }
}
