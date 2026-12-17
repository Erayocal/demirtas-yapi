<?php

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Session;

/** HTML kaçışlama: şablonlarda her değişken bununla basılır */
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Csrf::token()) . '">';
}

function csrf_token(): string { return Csrf::token(); }

/** Hatalı form sonrası kullanıcının girdiği değer */
function old(string $key, mixed $default = ''): mixed
{
    $old = Session::flashed('_old', []);
    return $old[$key] ?? $default;
}

function error_for(string $key): ?string
{
    return Session::flashed('_errors', [])[$key] ?? null;
}

function can(string $ability): bool { return Auth::can($ability); }

function flash(string $key): mixed { return Session::flashed($key); }

function asset(string $path): string
{
    $file = dirname(__DIR__) . '/public/' . ltrim($path, '/');
    return '/' . ltrim($path, '/') . (is_file($file) ? '?v=' . filemtime($file) : '');
}

/** Sorgu dizesini koruyarak ?key=value üretir (filtre ve sayfalama bağlantıları için) */
function qs(array $merge): string
{
    $q = array_filter(array_merge($_GET, $merge), fn ($v) => $v !== null && $v !== '');
    return $q ? '?' . http_build_query($q) : '';
}

/** RFC 4122 sürüm 4 UUID */
function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/**
 * Adlandırılmış adresler (şablonlarda sabit yol yazmamak için).
 * route('orders.show', $order) -> /siparisler/12
 */
function route(string $name, mixed $param = null, array $query = []): string
{
    static $map = [
        'landing' => '/', 'landing.demo' => '/demo-talep', 'landing.thanks' => '/demo-tesekkurler', 'landing.requests' => '/demo-talepleri',
        'accounts.statement.send' => '/cariler/{}/ekstre-gonder', 'login' => '/login', 'password.request' => '/parolami-unuttum', 'password.reset' => '/parola-sifirla', 'logout' => '/logout', 'home' => '/baslangic', 'dashboard' => '/panel',
        'accounts.index' => '/cariler', 'accounts.show' => '/cariler/{}', 'accounts.create' => '/cariler/yeni', 'accounts.store' => '/cariler',
        'accounts.edit' => '/cariler/{}/duzenle', 'accounts.update' => '/cariler/{}', 'accounts.statement' => '/cariler/{}/ekstre.pdf',
        'reports.aging' => '/raporlar/yaslandirma',
        'products.index' => '/urunler', 'products.show' => '/urunler/{}', 'stock.critical' => '/stok/kritik',
        'products.create' => '/urunler/yeni', 'products.store' => '/urunler', 'products.edit' => '/urunler/{}/duzenle',
        'products.update' => '/urunler/{}', 'products.receive' => '/urunler/{}/mal-kabul', 'products.transfer' => '/urunler/{}/transfer', 'products.count' => '/urunler/{}/sayim',
        'orders.index' => '/siparisler', 'orders.show' => '/siparisler/{}', 'orders.create' => '/siparisler/yeni', 'orders.store' => '/siparisler',
        'orders.approvals' => '/onaylar', 'orders.approve' => '/siparisler/{}/onay', 'orders.dispatch' => '/siparisler/{}/sevk',
        'orders.invoice' => '/siparisler/{}/fatura',
        'invoices.index' => '/faturalar', 'invoices.show' => '/faturalar/{}', 'invoices.ubl' => '/faturalar/{}/ubl.xml',
        'fx.purchase' => '/cariler/{}/doviz-fatura', 'fx.payment' => '/cariler/{}/doviz-odeme', 'orders.cancel' => '/siparisler/{}/iptal', 'fx.rates' => '/kurlar', 'fx.manual' => '/kurlar/manuel',
        'payments.create' => '/tahsilat/yeni', 'payments.store' => '/tahsilat', 'cheques.index' => '/cekler', 'cheques.settle' => '/cekler/{}',
        'import.index' => '/aktarim-raporu', 'import.download' => '/aktarim-raporu.xlsx',
        'assistant.index' => '/asistan', 'assistant.ask' => '/asistan', 'assistant.clear' => '/asistan/temizle',
        'invoices.return' => '/faturalar/{}/iade', 'invoices.slip' => '/faturalar/{}/gider-pusulasi.pdf', 'purchases.index' => '/alis-faturalari', 'purchases.create' => '/alis-faturalari/yeni',
        'purchases.store' => '/alis-faturalari', 'purchases.pay' => '/cariler/{}/odeme', 'purchases.return' => '/faturalar/{}/tedarikci-iade', 'audit.index' => '/islem-kaydi', 'backup' => '/yedek', 'users.index' => '/kullanicilar', 'users.create' => '/kullanicilar/yeni', 'users.store' => '/kullanicilar',
        'users.edit' => '/kullanicilar/{}/duzenle', 'users.update' => '/kullanicilar/{}', 'password.edit' => '/parola', 'password.update' => '/parola',
    ];
    $path = $map[$name] ?? throw new \InvalidArgumentException("Bilinmeyen route: $name");
    if (str_contains($path, '{}')) {
        $id = is_array($param) ? ($param['id'] ?? '') : $param;
        $path = str_replace('{}', rawurlencode((string) $id), $path);
    } elseif (is_array($param) && !isset($param['id'])) {
        $query = $param + $query;
    }
    return $path . ($query ? '?' . http_build_query($query) : '');
}

/** Menüde aktif sayfa */
function is_active(string $name): bool
{
    $path = \App\Core\Request::current()?->path ?? '';
    return $path === route($name);
}
