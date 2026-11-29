<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title')</title>
    <meta name="description" content="@yield('description')">
    <link rel="canonical" href="{{ url()->current() }}">
    <meta name="robots" content="@yield('robots', 'index, follow')">
    <meta property="og:type" content="website">
    <meta property="og:locale" content="tr_TR">
    <meta property="og:site_name" content="Kalfa">
    <meta property="og:title" content="@yield('title')">
    <meta property="og:description" content="@yield('description')">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ asset('img/kalfa/og.png') }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="theme-color" content="#c2410c">
    <link rel="icon" href="{{ asset('img/kalfa/icon.svg') }}" type="image/svg+xml">
    <meta name="kalfa-ga4" content="{{ config('services.tracking.ga4_id') }}">
    <meta name="kalfa-pixel" content="{{ config('services.tracking.meta_pixel_id') }}">
    @yield('head')
    @vite(['resources/css/app.css', 'resources/js/landing.js'])
</head>
<body class="bg-white text-ink antialiased">
<header class="sticky top-0 z-30 bg-white/90 backdrop-blur border-b border-stone-200">
    <div class="max-w-6xl mx-auto px-5 h-16 flex items-center justify-between">
        <a href="{{ route('landing') }}" class="flex items-center gap-2 font-extrabold text-xl tracking-tight" aria-label="Kalfa ana sayfa">
            <img src="{{ asset('img/kalfa/icon.svg') }}" alt="" width="30" height="30"> Kalfa</a>
        <nav class="hidden md:flex gap-7 text-sm text-stone-600" aria-label="Ana menü">
            <a href="{{ route('landing') }}#ozellikler" class="hover:text-ink">Özellikler</a>
            <a href="{{ route('landing') }}#saha" class="hover:text-ink">Saha satış</a>
            <a href="{{ route('landing') }}#fiyatlar" class="hover:text-ink">Fiyatlar</a>
            <a href="{{ route('landing') }}#sss" class="hover:text-ink">SSS</a>
        </nav>
        <div class="flex items-center gap-3">
            <a href="{{ route('login') }}" class="text-sm text-stone-600 hover:text-ink">Giriş</a>
            <a href="{{ route('landing') }}#demo" data-cta="header" class="btn-primary">Ücretsiz demo</a>
        </div>
    </div>
</header>
<main>@yield('content')</main>
<footer class="bg-stone-900 text-stone-400 text-sm">
    <div class="max-w-6xl mx-auto px-5 py-10 grid md:grid-cols-3 gap-8">
        <div><div class="text-white font-bold text-lg mb-2">Kalfa</div><p>Yapı market ve hırdavat toptancıları için ön muhasebe, stok ve saha satış programı.</p></div>
        <div><div class="text-white font-semibold mb-2">İletişim</div><p>Sivas · Türkiye<br>merhaba@kalfa.app (örnek)</p></div>
        <div><div class="text-white font-semibold mb-2">Yasal</div><p><a class="underline" href="{{ route('landing') }}#kvkk">KVKK aydınlatma metni</a><br>Bu site bir iş başvurusu değerlendirme projesidir; Kalfa ve Demirtaş Yapı Market hayalidir.</p></div>
    </div>
</footer>
<div id="consent" hidden class="fixed bottom-4 inset-x-4 md:left-auto md:right-4 md:max-w-md z-40 card p-4 text-sm shadow-lg">
    <p class="mb-3">Siteyi geliştirmek ve reklamlarımızın etkisini ölçmek için Google Analytics ve Meta Pixel çerezlerini kullanmak istiyoruz. Onay vermezseniz hiçbir ölçüm çerezi yüklenmez.</p>
    <div class="flex gap-2 justify-end"><button data-reject class="btn-ghost">Reddet</button><button data-accept class="btn-primary">Kabul et</button></div>
</div>
</body>
</html>
