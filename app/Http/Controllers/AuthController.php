<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $cred = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (!Auth::attempt($cred + ['is_active' => true], $request->boolean('remember'))) {
            AuditLog::record('login_failed', null, null, ['email' => $cred['email']]);
            return back()->withInput($request->only('email'))->withErrors(['email' => 'E-posta veya parola hatalı.']);
        }
        $request->session()->regenerate();     // session fixation koruması
        AuditLog::record('login', $request->user());
        return redirect()->intended(route('home'));
    }

    public function logout(Request $request)
    {
        AuditLog::record('logout', $request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }

    /** Rolüne göre ilk ekran */
    public function home(Request $request)
    {
        return match ($request->user()->role) {
            'patron' => redirect()->route('dashboard'),
            'muhasebe' => redirect()->route('reports.aging'),
            'depo' => redirect()->route('orders.index'),
            default => redirect()->route('orders.index'),
        };
    }
}
