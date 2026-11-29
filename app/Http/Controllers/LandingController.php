<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Kalfa tanıtım sitesi: ana sayfa, demo talep formu, teşekkür sayfası, robots/sitemap. */
class LandingController extends Controller
{
    public const PLANS = [
        ['key' => 'baslangic', 'name' => 'Başlangıç', 'monthly' => 1490, 'yearly' => 1240, 'for' => 'Tek depolu, saha satışı yeni başlayan bayiler',
            'features' => ['1 depo', '3 web kullanıcısı', '1 saha satışçı (mobil)', 'Cari, stok, irsaliye, fatura', 'e-Fatura XML (UBL-TR)', 'Excel\'den veri aktarımı']],
        ['key' => 'toptanci', 'name' => 'Toptancı', 'monthly' => 2990, 'yearly' => 2490, 'for' => 'Demirtaş gibi 2 depolu, 4-5 plasiyerli toptancılar', 'popular' => true,
            'features' => ['2 depo + transfer', '8 web kullanıcısı', '5 saha satışçı (internetsiz)', 'Risk limiti + çek portföyü', 'EUR cari, TCMB kuru, otomatik kur farkı', 'Patron paneli + yapay zekâ asistanı']],
        ['key' => 'bolge', 'name' => 'Bölge', 'monthly' => 5490, 'yearly' => 4590, 'for' => 'Çok şubeli, bölge bayileri',
            'features' => ['Sınırsız depo', '20 web kullanıcısı', '15 saha satışçı', 'Öncelikli destek (aynı gün)', 'Yerinde kurulum ve eğitim', 'Özel rapor ve entegrasyon']],
    ];

    public function index(Request $request)
    {
        if ($request->user()) return redirect()->route('home');
        return view('landing.index', ['plans' => self::PLANS]);
    }

    public function store(Request $request)
    {
        // Bot tuzağı: insanlar görmez, botlar doldurur
        if (filled($request->input('website'))) return redirect()->route('landing.thanks');

        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'company' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'regex:/^[0-9 +()\-]{10,20}$/'], 'email' => ['nullable', 'email', 'max:150'],
            'city' => ['required', 'string', 'max:50'], 'field_sales' => ['nullable', 'in:0,1-2,3-5,6-10,10+'],
            'message' => ['nullable', 'string', 'max:1000'], 'kvkk' => ['accepted'],
            'utm_source' => ['nullable', 'string', 'max:100'], 'utm_medium' => ['nullable', 'string', 'max:100'],
            'utm_campaign' => ['nullable', 'string', 'max:150'], 'utm_term' => ['nullable', 'string', 'max:150'],
            'gclid' => ['nullable', 'string', 'max:255'], 'fbclid' => ['nullable', 'string', 'max:255'],
        ], ['kvkk.accepted' => 'Aydınlatma metnini onaylamanız gerekiyor.']);

        $id = DB::table('demo_requests')->insertGetId([
            ...array_diff_key($d, ['kvkk' => 1]), 'kvkk_consent' => true,
            'landing_page' => substr((string) $request->headers->get('referer'), 0, 255), 'ip' => $request->ip(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditLog::record('demo_request', null, null, ['id' => $id, 'firma' => $d['company'], 'kaynak' => $d['utm_source'] ?? 'doğrudan']);
        // Dönüşüm teşekkür sayfasında ölçülür (GA4 generate_lead + Meta Lead); flash ile sadece gerçek gönderimde tetiklenir
        return redirect()->route('landing.thanks')->with('lead_converted', true);
    }

    public function thanks(Request $request)
    {
        return view('landing.thanks', ['converted' => (bool) $request->session()->get('lead_converted')]);
    }

    public function robots()
    {
        return response("User-agent: *\nAllow: /\nDisallow: /login\nDisallow: /panel\nDisallow: /cariler\nDisallow: /api/\n\nSitemap: " . url('/sitemap.xml') . "\n", 200, ['Content-Type' => 'text/plain']);
    }

    public function sitemap()
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<url><loc>' . url('/') . '</loc><changefreq>weekly</changefreq><priority>1.0</priority></url>'
            . '</urlset>';
        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    /** Patron: gelen demo talepleri */
    public function requests()
    {
        return view('landing.requests', ['rows' => DB::table('demo_requests')->latest('id')->paginate(50)]);
    }
}
