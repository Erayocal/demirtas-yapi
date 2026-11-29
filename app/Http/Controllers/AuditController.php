<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditController extends Controller
{
    public function index(Request $request)
    {
        $logs = AuditLog::with('user')
            ->when($request->input('kullanici'), fn ($q, $u) => $q->where('user_id', $u))
            ->when($request->input('islem'), fn ($q, $e) => $q->where('event', $e))
            ->latest('id')->paginate(50)->withQueryString();
        return view('audit.index', ['logs' => $logs]);
    }
}
