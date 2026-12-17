<?php

namespace App\Core;

/**
 * Küçük yönlendirici. Her route bir denetleyici metoduna ve ara katman listesine bağlanır:
 *   auth          oturum açmış kullanıcı (değilse /login'e yönlendirir)
 *   guest         oturum açmamış kullanıcı
 *   api           Bearer token ile kimlik (mobil)
 *   can:<yetki>   Permissions::MAP'e göre yetki; yoksa 403 (menüde gizlemek yetmez, URL elle yazılsa da)
 *   throttle:N,D  D dakikada en fazla N istek (kullanıcı veya IP başına)
 * POST isteklerinde (API hariç) CSRF token'ı her zaman kontrol edilir.
 * {id} parametreleri yalnızca rakam kabul eder.
 */
final class Router
{
    private array $routes = [];

    public function get(string $path, array $handler, array $mw = []): void { $this->add(['GET'], $path, $handler, $mw); }
    public function post(string $path, array $handler, array $mw = []): void { $this->add(['POST'], $path, $handler, $mw); }
    public function match(array $methods, string $path, array $handler, array $mw = []): void { $this->add($methods, $path, $handler, $mw); }

    private function add(array $methods, string $path, array $handler, array $mw): void
    {
        $regex = '#^' . preg_replace('#\\\\\{(\w+)\\\\\}#', '(?P<$1>\d+)', preg_quote($path, '#')) . '$#u';
        $this->routes[] = compact('methods', 'path', 'regex', 'handler', 'mw');
    }

    /** @return array<int, array{methods: string[], path: string, mw: string[]}> (testler: tüm adresleri tarar) */
    public function routes(): array
    {
        return array_map(fn ($r) => ['methods' => $r['methods'], 'path' => $r['path'], 'mw' => $r['mw']], $this->routes);
    }

    public function dispatch(Request $r): Response
    {
        $allowed = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $r->path, $m)) continue;
            $allowed = true;
            if (!in_array($r->method, $route['methods'], true) && !($r->method === 'HEAD' && in_array('GET', $route['methods'], true))) continue;
            $r->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            if ($r->method === 'POST' && !$r->isApi()) Csrf::check($r);
            foreach ($route['mw'] as $mw) {
                $res = $this->middleware($mw, $r);
                if ($res) return $res;
            }
            [$class, $method] = $route['handler'];
            $out = (new $class())->$method($r);
            return $out instanceof Response ? $out : Response::html((string) $out);
        }
        throw new HttpException($allowed ? 405 : 404);
    }

    private function middleware(string $mw, Request $r): ?Response
    {
        [$name, $arg] = array_pad(explode(':', $mw, 2), 2, null);
        switch ($name) {
            case 'auth':
                // Boşta kalan oturum 2 saat sonra kapanır (ortak bilgisayarda açık unutulan ekran)
                $last = (int) Session::get('last_seen', 0);
                if (Auth::user() && $last && time() - $last > (int) Config::get('SESSION_IDLE_MINUTES', 120) * 60) {
                    Auth::logout();
                    Session::flash('error', 'Uzun süre işlem yapılmadığı için oturum kapandı, lütfen tekrar giriş yapın.');
                }
                if (Auth::user()) Session::put('last_seen', time());
                if (!Auth::user()) {
                    if ($r->wantsJson()) return Response::json(['message' => 'Oturum açılmamış'], 401);
                    Session::put('intended', $r->path);
                    return Response::redirect('/login');
                }
                return null;
            case 'guest':
                return Auth::user() ? Response::redirect('/baslangic') : null;
            case 'api':
                $u = Auth::userFromToken($r->bearerToken());
                if (!$u) return Response::json(['message' => 'Oturum açılmamış'], 401);
                Auth::setUser($u);
                return null;
            case 'can':
                if (!Auth::can($arg)) {
                    if ($r->wantsJson()) return Response::json(['message' => 'Bu işlem için yetkiniz yok'], 403);
                    throw new HttpException(403);
                }
                return null;
            case 'throttle':
                [$max, $minutes] = array_map('intval', explode(',', $arg));
                $key = 'thr|' . $r->path . '|' . (Auth::id() ?? $r->ip());
                if (!RateLimiter::hit($key, $max, $minutes * 60)) {
                    if ($r->wantsJson()) return Response::json(['message' => 'Çok fazla deneme. Lütfen biraz bekleyin.'], 429);
                    throw new HttpException(429);
                }
                return null;
        }
        throw new \LogicException("Bilinmeyen ara katman: $mw");
    }
}
