<?php

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;

final class AuthController
{
    public function showLogin(Request $r): Response
    {
        return View::page('auth/login');
    }

    public function login(Request $r): Response
    {
        $cred = Validator::validate($r->body, ['email' => 'required|email', 'password' => 'required|string'], ['email' => 'E-posta', 'password' => 'Parola']);
        $user = Auth::attempt($cred['email'], $cred['password']);
        if (!$user) {
            Audit::record('login_failed', 'system', null, null, ['email' => $cred['email']]);
            return Response::redirect('/login')->with('_errors', ['email' => 'E-posta veya parola hatalı.'])->with('_old', ['email' => $cred['email']]);
        }
        Auth::login($user);                 // oturum kimliği yenilenir (session fixation koruması)
        Audit::record('login', 'users', (int) $user['id']);
        $to = Session::get('intended', '/baslangic');
        Session::forget('intended');
        return Response::redirect(str_starts_with($to, '/') && !str_starts_with($to, '//') ? $to : '/baslangic');
    }

    public function logout(Request $r): Response
    {
        Audit::record('logout', 'users', Auth::id());
        Auth::logout();
        return Response::redirect('/login');
    }

    /** Rolüne göre ilk ekran */
    public function home(Request $r): Response
    {
        // Tarayıcı Referer göndermezse "geri" yönlendirmesi buraya düşer; hata/başarı mesajı bu ara adımda kaybolmasın
        \App\Core\Session::reflash();
        return Response::redirect(match (Auth::role()) {
            'patron' => route('dashboard'),
            'muhasebe' => route('reports.aging'),
            default => route('orders.index'),
        });
    }
}
