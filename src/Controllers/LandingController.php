<?php

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Core\View;

/** Kalfa tanıtım sitesi: ana sayfa, demo talep formu, teşekkür sayfası, robots/sitemap. */
final class LandingController
{
    public const PLANS = [
        ['key' => 'baslangic', 'name' => 'Başlangıç', 'monthly' => 1490, 'yearly' => 1240, 'for' => 'Tek depolu, saha satışı yeni başlayan bayiler',
            'features' => ['1 depo', '3 web kullanıcısı', '1 saha satışçı (mobil)', 'Cari, stok, irsaliye, fatura', 'e-Fatura XML (UBL-TR)', 'Excel\'den veri aktarımı']],
        ['key' => 'toptanci', 'name' => 'Toptancı', 'monthly' => 2990, 'yearly' => 2490, 'for' => 'Demirtaş gibi 2 depolu, 4-5 plasiyerli toptancılar', 'popular' => true,
            'features' => ['2 depo + transfer', '8 web kullanıcısı', '5 saha satışçı (internetsiz)', 'Risk limiti + çek portföyü', 'EUR cari, TCMB kuru, otomatik kur farkı', 'Patron paneli + yapay zekâ asistanı']],
        ['key' => 'bolge', 'name' => 'Bölge', 'monthly' => 5490, 'yearly' => 4590, 'for' => 'Çok şubeli, bölge bayileri',
            'features' => ['Sınırsız depo', '20 web kullanıcısı', '15 saha satışçı', 'Öncelikli destek (aynı gün)', 'Yerinde kurulum ve eğitim', 'Özel rapor ve entegrasyon']],
    ];

    public function index(Request $r): Response
    {
        if (Auth::user()) return Response::redirect(route('home'));
        return Response::html(View::render('landing/index', ['plans' => self::PLANS, 'baseUrl' => self::baseUrl($r)], null));
    }

    public function store(Request $r): Response
    {
        // Bot tuzağı: insanlar görmez, botlar doldurur
        if (trim((string) $r->input('website', '')) !== '') return Response::redirect(route('landing.thanks'));
        $d = Validator::validate($r->body, [
            'name' => 'required|string|max:100', 'company' => 'required|string|max:150', 'phone' => 'required|string|max:20',
            'email' => 'nullable|email|max:150', 'city' => 'required|string|max:50', 'field_sales' => 'nullable|in:0,1-2,3-5,6-10,10+',
            'message' => 'nullable|string|max:1000', 'kvkk' => 'accepted',
            'utm_source' => 'nullable|string|max:100', 'utm_medium' => 'nullable|string|max:100',
            'utm_campaign' => 'nullable|string|max:150', 'utm_term' => 'nullable|string|max:150',
            'gclid' => 'nullable|string|max:255', 'fbclid' => 'nullable|string|max:255',
        ], ['name' => 'Ad soyad', 'company' => 'Firma', 'phone' => 'Telefon', 'email' => 'E-posta', 'city' => 'İl', 'kvkk' => 'Aydınlatma metni']);
        if (!preg_match('/^[0-9 +()\-]{10,20}$/', $d['phone'])) throw new ValidationException(['phone' => 'Telefon numarası geçersiz.']);
        unset($d['kvkk']);
        $id = Db::insert('demo_requests', $d + ['kvkk_consent' => 1,
            'landing_page' => mb_substr((string) ($r->server['HTTP_REFERER'] ?? ''), 0, 255), 'ip' => $r->ip()]);
        Audit::record('demo_request', 'demo_requests', $id, null, ['firma' => $d['company'], 'kaynak' => $d['utm_source'] ?? 'doğrudan']);
        // Dönüşüm teşekkür sayfasında ölçülür (GA4 generate_lead + Meta Lead); flash ile sadece gerçek gönderimde tetiklenir
        return Response::redirect(route('landing.thanks'))->with('lead_converted', true);
    }

    public function thanks(Request $r): Response
    {
        return Response::html(View::render('landing/thanks', ['converted' => (bool) Session::flashed('lead_converted'), 'baseUrl' => self::baseUrl($r)], null));
    }

    public function robots(Request $r): Response
    {
        return new Response("User-agent: *\nAllow: /\nDisallow: /login\nDisallow: /panel\nDisallow: /cariler\nDisallow: /api/\n\nSitemap: "
            . self::baseUrl($r) . "/sitemap.xml\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public function sitemap(Request $r): Response
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<url><loc>' . e(self::baseUrl($r)) . '/</loc><changefreq>weekly</changefreq><priority>1.0</priority></url>'
            . '</urlset>';
        return new Response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /** Sağlık kontrolü (barındırma platformu için) */
    public function health(Request $r): Response
    {
        Db::value('SELECT 1');
        return new Response('ok', 200, ['Content-Type' => 'text/plain']);
    }

    /** Patron: gelen demo talepleri */
    public function requests(Request $r): Response
    {
        return View::page('landing/requests', ['rows' => Paginator::query('SELECT * FROM demo_requests ORDER BY id DESC', [])]);
    }

    /** Mutlak adres (canonical, OG, sitemap). APP_URL tanımlıysa o kullanılır. */
    public static function baseUrl(Request $r): string
    {
        $url = \App\Core\Config::get('APP_URL');
        if ($url) return rtrim((string) $url, '/');
        return ($r->isSecure() ? 'https' : 'http') . '://' . ($r->server['HTTP_HOST'] ?? 'localhost');
    }
}
