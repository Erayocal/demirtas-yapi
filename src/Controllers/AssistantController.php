<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Services\Assistant\AssistantService;

final class AssistantController
{
    public const EXAMPLES = [
        'Bu ay en çok borcu olan 5 müşteri kim?',
        'Geçen haftaya göre çimento satışı ne durumda?',
        'Vadesi 90 günü geçen alacaklarımız ne kadar?',
        'Önümüzdeki 30 günde kasaya ne girecek?',
        'Kritik stokta hangi ürünler var?',
        'Bu ay en kârlı 5 ürün hangisi?',
    ];

    /** Testlerde sahte dil modeli verilebilir */
    public static ?AssistantService $service = null;

    public function index(Request $r): Response
    {
        return View::page('assistant/index', ['history' => Session::get('assistant_history', []), 'examples' => self::EXAMPLES,
            'configured' => (bool) Config::get('GEMINI_API_KEY')]);
    }

    public function ask(Request $r): Response
    {
        $q = Validator::validate($r->body, ['question' => 'required|string|max:1000'], ['question' => 'Soru'])['question'];
        $history = Session::get('assistant_history', []);
        $res = (self::$service ?? new AssistantService())->ask($q, Auth::user(),
            array_map(fn ($h) => ['role' => $h['role'], 'text' => $h['text']], $history));
        $history[] = ['role' => 'user', 'text' => $q];
        $history[] = ['role' => 'model', 'text' => $res['answer'], 'tools' => $res['tools']];
        Session::put('assistant_history', array_slice($history, -20));
        return Response::redirect(route('assistant.index'));
    }

    public function clear(Request $r): Response
    {
        Session::forget('assistant_history');
        return Response::redirect(route('assistant.index'));
    }
}
