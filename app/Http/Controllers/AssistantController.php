<?php

namespace App\Http\Controllers;

use App\Services\Assistant\AssistantService;
use App\Services\SalesException;
use Illuminate\Http\Request;

class AssistantController extends Controller
{
    public const EXAMPLES = [
        'Bu ay en çok borcu olan 5 müşteri kim?',
        'Geçen haftaya göre çimento satışı ne durumda?',
        'Vadesi 90 günü geçen alacaklarımız ne kadar?',
        'Önümüzdeki 30 günde kasaya ne girecek?',
        'Kritik stokta hangi ürünler var?',
        'Bu ay en kârlı 5 ürün hangisi?',
    ];

    public function index(Request $request)
    {
        return view('assistant.index', ['history' => $request->session()->get('assistant_history', []), 'examples' => self::EXAMPLES,
            'configured' => (bool) config('services.gemini.key')]);
    }

    public function ask(Request $request, AssistantService $assistant)
    {
        $q = $request->validate(['question' => ['required', 'string', 'max:1000']])['question'];
        $history = $request->session()->get('assistant_history', []);
        try {
            $r = $assistant->ask($q, $request->user(), array_map(fn ($h) => ['role' => $h['role'], 'text' => $h['text']], $history));
        } catch (SalesException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
        $history[] = ['role' => 'user', 'text' => $q];
        $history[] = ['role' => 'model', 'text' => $r['answer'], 'tools' => $r['tools']];
        $request->session()->put('assistant_history', array_slice($history, -20));
        return redirect()->route('assistant.index');
    }

    public function clear(Request $request)
    {
        $request->session()->forget('assistant_history');
        return redirect()->route('assistant.index');
    }
}
