@extends('landing.layout')
{{-- Anahtar kelime hedefi: "yapı market programı", "hırdavat programı", "toptancı programı", "saha satış / plasiyer programı",
     "stok takip programı", "ön muhasebe programı", "çek takip". Başlık ≤ 60, açıklama ≤ 155 karakter. --}}
@section('title', 'Kalfa | Yapı Market ve Hırdavat Toptancı Programı')
@section('description', 'Hırdavat ve yapı malzemesi toptancıları için ön muhasebe, stok ve saha satış programı. Torba-kg, risk limiti, internetsiz plasiyer siparişi. Ücretsiz demo.')
@section('head')
@php
    $faq = [
        ['Kalfa hangi işletmeler için?', 'Hırdavat, yapı market ve inşaat malzemesi toptancıları ile bayileri için tasarlandı: torba ve ton ile alınıp kilogramla satılan ürünler, çekle çalışan müşteriler, sahada sipariş toplayan plasiyerler ve birden fazla depo.'],
        ['Excel\'deki cari ve stok listelerimi aktarabilir miyim?', 'Evet. Mevcut Excel listeleriniz kontrol edilerek aktarılır; hatalı VKN, mükerrer cari, farklı yazılmış tutarlar ve bozuk barkodlar tek tek raporlanır. Aktarım tekrar çalıştırılsa da kayıtlar çoğalmaz.'],
        ['Plasiyerler internet yokken sipariş girebilir mi?', 'Evet. Android uygulaması müşteri ve ürün listesini telefonda saklar; internet yokken girilen siparişler bağlantı gelince otomatik gönderilir ve aynı sipariş iki kez oluşmaz.'],
        ['e-Fatura kesebiliyor muyum?', 'Kalfa her fatura için GİB UBL-TR 1.2 formatında, şemaya uygun e-Fatura XML\'i üretir. Gönderim, anlaşmalı özel entegratörünüz üzerinden yapılır.'],
        ['Kurulum ve eğitim ücretli mi?', 'Toptancı ve Bölge paketlerinde veri aktarımı ve uzaktan eğitim ücretsizdir. Bölge paketinde yerinde kurulum dahildir.'],
    ];
    $ld = [
        '@context' => 'https://schema.org',
        '@graph' => [
            ['@type' => 'SoftwareApplication', 'name' => 'Kalfa', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web, Android',
                'description' => 'Yapı market ve hırdavat toptancıları için ön muhasebe, stok ve saha satış programı.', 'inLanguage' => 'tr',
                'offers' => ['@type' => 'AggregateOffer', 'priceCurrency' => 'TRY', 'lowPrice' => '1240', 'highPrice' => '5490', 'offerCount' => '3']],
            ['@type' => 'Organization', 'name' => 'Kalfa', 'url' => url('/'), 'logo' => asset('img/kalfa/icon.svg'),
                'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Sivas', 'addressCountry' => 'TR']],
            ['@type' => 'FAQPage', 'mainEntity' => array_map(fn ($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)],
        ],
    ];
@endphp
<script type="application/ld+json">{!! json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
@endsection
@section('content')
{{-- HERO --}}
<section class="bg-gradient-to-b from-brand-50 to-white">
    <div class="max-w-6xl mx-auto px-5 pt-14 pb-16 grid lg:grid-cols-2 gap-10 items-center">
        <div>
            <p class="text-brand-700 font-semibold text-sm mb-3">Yapı market · hırdavat · inşaat malzemesi toptancıları için</p>
            <h1 class="text-4xl md:text-5xl font-extrabold tracking-tight leading-tight">Siparişi sahada al,<br>borcu tek tıkla gör.</h1>
            <p class="mt-5 text-lg text-stone-600">Kalfa; cari, stok, irsaliye, fatura ve plasiyer siparişini tek sistemde toplar. Torbayla alıp kiloyla satarsınız, çekin vadesini kaçırmazsınız, limiti aşan müşteri patron onayı olmadan mal alamaz.</p>
            <div class="mt-7 flex flex-wrap gap-3">
                <a href="#demo" data-cta="hero" class="btn-primary text-base px-6 py-3">Ücretsiz demo isteyin</a>
                <a href="#fiyatlar" data-cta="hero_pricing" class="btn-ghost text-base px-6 py-3">Fiyatları görün</a>
            </div>
            <ul class="mt-6 flex flex-wrap gap-x-6 gap-y-2 text-sm text-stone-600">
                <li>✓ Excel'den aktarım dahil</li><li>✓ İnternetsiz saha siparişi</li><li>✓ GİB UBL-TR e-Fatura XML</li>
            </ul>
        </div>
        <figure class="card overflow-hidden shadow-xl">
            <img src="{{ asset('img/kalfa/ekran-panel.png') }}" alt="Kalfa patron paneli: günlük satış, tahsilat, vadesi geçen alacaklar ve 30 günlük nakit tahmini" width="1280" height="800" class="w-full h-auto" fetchpriority="high">
        </figure>
    </div>
</section>

{{-- SORUNLAR --}}
<section class="max-w-6xl mx-auto px-5 py-16">
    <h2 class="text-3xl font-bold tracking-tight text-center">Tanıdık geldi mi?</h2>
    <div class="mt-10 grid md:grid-cols-3 gap-5">
        @foreach ([
            ['WhatsApp\'tan gelen sipariş kayboluyor', 'Plasiyer yazıyor, depo görmüyor; bazen aynı sipariş iki kez giriliyor.'],
            ['Kimin ne kadar borcu var, kimse bilmiyor', 'Cari hesaplar Excel\'de; vadesi geçen alacak ancak ay sonunda fark ediliyor.'],
            ['Stok hiçbir zaman tutmuyor', 'Torba, ton, kilo karışıyor; iki depo arasında giden mal kayıt dışı kalıyor.'],
            ['Borcunu ödemeyen yine mal alıyor', 'Risk limiti kâğıt üzerinde; portföydeki çek hiç hesaba girmiyor.'],
            ['Euro\'lu tedarikçide kur farkı elle', 'Her ödemede kur, fark, düzeltme... hesap makinesiyle.'],
            ['Patron günün durumunu soruyor', 'Ne sattık, ne tahsil ettik, önümüzdeki ay kasaya ne girecek?'],
        ] as [$t, $d])
            <div class="card p-6"><h3 class="font-semibold">{{ $t }}</h3><p class="text-stone-600 text-sm mt-2">{{ $d }}</p></div>
        @endforeach
    </div>
</section>

{{-- ÖZELLİKLER --}}
<section id="ozellikler" class="bg-stone-50 border-y border-stone-200">
    <div class="max-w-6xl mx-auto px-5 py-16">
        <h2 class="text-3xl font-bold tracking-tight">Toptancının diliyle yazıldı</h2>
        <p class="text-stone-600 mt-2 max-w-2xl">Genel ön muhasebe programlarında olmayan, yapı malzemesi ticaretinin günlük ihtiyaçları kutudan çıktığı gibi hazır.</p>
        <div class="mt-10 grid md:grid-cols-2 lg:grid-cols-3 gap-5">
            @foreach ([
                ['Torba ↔ kg, ton ↔ kg', 'Çimentoyu torbayla, demiri tonla alın; kilogramla satın. Fiyat ve stok birimler arasında otomatik çevrilir.'],
                ['Kısmi sevk', '100 torbalık siparişin 60\'ı bugün, 40\'ı sonra. Her sevk irsaliyesi stoğu anında düşer, kalan otomatik izlenir.'],
                ['Risk limiti + çek', 'Risk = bakiye + portföydeki çekler + açık siparişler. Limiti aşan sipariş patron onayına düşer.'],
                ['Doğru KDV ve iskonto', 'Satır ve fatura altı iskonto, aynı faturada %20-%10-%1 KDV; kuruşu kuruşuna, GİB kurallarına uygun.'],
                ['Euro\'lu tedarikçi', 'Kur TCMB\'den otomatik; ödeme anında kur farkı kendiliğinden hesaplanıp cariye işlenir.'],
                ['Yaşlandırma ve ekstre', '0-30 / 31-60 / 61-90 / 90+ gün alacaklar tek ekranda; cari ekstresi PDF olarak hazır.'],
                ['İki depo, tek gerçek', 'Her stok değişikliği bir hareket: transfer, sayım, sevk. Geçmiş herhangi bir günün stoğu görülebilir.'],
                ['e-Fatura XML', 'Her fatura için GİB UBL-TR 1.2 XML\'i; şemaya karşı doğrulanmış, entegratörünüze hazır.'],
                ['Yetki ve iz kaydı', 'Patron, muhasebe, depo, satışçı: herkes yalnızca kendi ekranını görür. Kim neyi değiştirdi, kayıtlı.'],
            ] as [$t, $d])
                <div class="card p-6"><div class="w-9 h-9 rounded-lg bg-brand-100 text-brand-700 grid place-items-center font-bold mb-3">✓</div><h3 class="font-semibold">{{ $t }}</h3><p class="text-stone-600 text-sm mt-2">{{ $d }}</p></div>
            @endforeach
        </div>
    </div>
</section>

{{-- SAHA SATIŞ --}}
<section id="saha" class="max-w-6xl mx-auto px-5 py-16 grid lg:grid-cols-2 gap-10 items-center">
    <figure class="card overflow-hidden shadow-lg order-2 lg:order-1"><img src="{{ asset('img/kalfa/ekran-siparis.png') }}" alt="Kalfa'da kısmi sevk edilen sipariş: sevk edilen, kalan miktar ve irsaliyeler" width="1280" height="800" class="w-full h-auto" loading="lazy"></figure>
    <div class="order-1 lg:order-2">
        <h2 class="text-3xl font-bold tracking-tight">Plasiyeriniz köyde, şantiyede, çekmeyen yerde bile sipariş alır</h2>
        <ul class="mt-6 space-y-3 text-stone-700">
            <li>📱 <b>Android uygulaması:</b> müşterinin bakiyesini, vadesi geçen borcunu ve kalan limitini sahada görür.</li>
            <li>📶 <b>İnternetsiz çalışır:</b> sipariş telefonda bekler, bağlantı gelince kendiliğinden gönderilir.</li>
            <li>🔁 <b>Çift sipariş yok:</b> bağlantı kopup tekrar gönderilse bile sistemde tek sipariş oluşur.</li>
            <li>⛔ <b>Bloke müşteri:</b> konkordato ilan etmiş veya limiti aşmış müşteriye satış kontrolsüz yapılamaz.</li>
        </ul>
    </div>
</section>

{{-- PATRON + AI --}}
<section class="bg-stone-900 text-white">
    <div class="max-w-6xl mx-auto px-5 py-16 grid lg:grid-cols-2 gap-10 items-center">
        <div>
            <h2 class="text-3xl font-bold tracking-tight">Akşam tek ekran, tek soru</h2>
            <p class="mt-4 text-stone-300">Patron paneli günün satışını, tahsilatını, vadesi geçen alacakları ve önümüzdeki 30 günde kasaya girecek parayı gösterir. Yapay zekâ asistanına Türkçe sorun:</p>
            <ul class="mt-5 space-y-2 text-stone-200">
                <li class="card bg-stone-800 border-stone-700 px-4 py-2">“Bu ay en çok borcu olan 5 müşteri kim?”</li>
                <li class="card bg-stone-800 border-stone-700 px-4 py-2">“Geçen haftaya göre çimento satışı ne durumda?”</li>
            </ul>
            <p class="mt-4 text-sm text-stone-400">Asistan yalnızca okur; hiçbir kaydı değiştiremez veya silemez.</p>
        </div>
        <figure class="card overflow-hidden"><img src="{{ asset('img/kalfa/ekran-yaslandirma.png') }}" alt="Kalfa alacak yaşlandırma raporu: vadesi gelmemiş, 0-30, 31-60, 61-90 ve 90+ gün" width="1280" height="800" class="w-full h-auto" loading="lazy"></figure>
    </div>
</section>

{{-- GEÇİŞ --}}
<section class="max-w-6xl mx-auto px-5 py-16">
    <div class="card p-8 md:p-10 grid md:grid-cols-3 gap-8 items-center">
        <div class="md:col-span-2">
            <h2 class="text-2xl font-bold">Excel'den bir günde geçin, hiçbir satır kaybolmasın</h2>
            <p class="text-stone-600 mt-3">Muhasebecinizin yıllardır tuttuğu listeler olduğu gibi aktarılır: farklı yazılmış tutarlar, mükerrer cariler, Excel'in sildiği VKN sıfırları, bozuk barkodlar düzeltilir; düzeltilen ve aktarılamayan her satır gerekçesiyle raporlanır.</p>
        </div>
        <div class="text-center"><div class="text-5xl font-extrabold text-brand-700">810</div><div class="text-sm text-stone-500 mt-1">satırlık örnek aktarımda<br>kaybolan satır: <b>0</b></div></div>
    </div>
</section>

{{-- FİYATLAR --}}
<section id="fiyatlar" class="bg-stone-50 border-y border-stone-200">
    <div class="max-w-6xl mx-auto px-5 py-16">
        <div class="text-center">
            <h2 class="text-3xl font-bold tracking-tight">Şeffaf fiyat, gizli kalem yok</h2>
            <p class="text-stone-600 mt-2">Tüm paketlerde mobil uygulama ve güncellemeler dahil. Fiyatlara KDV dahil değildir.</p>
            <div class="inline-flex mt-6 rounded-lg border border-stone-300 bg-white p-1 text-sm" role="group" aria-label="Ödeme dönemi">
                <button data-price-toggle="monthly" class="is-active px-4 py-1.5 rounded-md [&.is-active]:bg-brand-600 [&.is-active]:text-white">Aylık</button>
                <button data-price-toggle="yearly" class="px-4 py-1.5 rounded-md [&.is-active]:bg-brand-600 [&.is-active]:text-white">Yıllık (2 ay hediye)</button>
            </div>
        </div>
        <div class="mt-10 grid md:grid-cols-3 gap-5">
            @foreach ($plans as $p)
                <div class="card p-6 flex flex-col {{ !empty($p['popular']) ? 'ring-2 ring-brand-600 relative' : '' }}">
                    @if(!empty($p['popular']))<span class="badge bg-brand-600 text-white absolute -top-3 left-6">En çok tercih edilen</span>@endif
                    <h3 class="text-lg font-bold">{{ $p['name'] }}</h3>
                    <p class="text-sm text-stone-500 mt-1 min-h-10">{{ $p['for'] }}</p>
                    <div class="mt-4"><span class="text-4xl font-extrabold" data-monthly="{{ number_format($p['monthly'], 0, ',', '.') }} ₺" data-yearly="{{ number_format($p['yearly'], 0, ',', '.') }} ₺">{{ number_format($p['monthly'], 0, ',', '.') }} ₺</span><span class="text-stone-500"> / ay</span></div>
                    <p class="text-xs text-stone-500 h-4" data-period-note hidden>yıllık peşin: {{ number_format($p['yearly'] * 12, 0, ',', '.') }} ₺</p>
                    <ul class="mt-5 space-y-2 text-sm flex-1">@foreach ($p['features'] as $f)<li>✓ {{ $f }}</li>@endforeach</ul>
                    <a href="#demo" data-cta="pricing_{{ $p['key'] }}" class="{{ !empty($p['popular']) ? 'btn-primary' : 'btn-ghost' }} justify-center mt-6">Demo isteyin</a>
                </div>
            @endforeach
        </div>
        <p class="text-center text-xs text-stone-500 mt-6">e-Fatura gönderimi için entegratör kontör ücreti ayrıca entegratörünüze ödenir.</p>
    </div>
</section>

{{-- SSS --}}
<section id="sss" class="max-w-3xl mx-auto px-5 py-16">
    <h2 class="text-3xl font-bold tracking-tight text-center">Sık sorulan sorular</h2>
    <div class="mt-8 space-y-3">
        @foreach ($faq as [$q, $a])
            <details class="card p-5"><summary class="font-semibold cursor-pointer">{{ $q }}</summary><p class="text-stone-600 mt-3">{{ $a }}</p></details>
        @endforeach
    </div>
</section>

{{-- DEMO FORMU --}}
<section id="demo" class="bg-brand-50 border-t border-brand-100">
    <div class="max-w-6xl mx-auto px-5 py-16 grid lg:grid-cols-2 gap-10">
        <div>
            <h2 class="text-3xl font-bold tracking-tight">30 dakikalık ücretsiz demo</h2>
            <p class="mt-4 text-stone-700">Kendi ürünleriniz ve kendi Excel listenizle gösterelim. Formu doldurun, iş günü içinde arayalım.</p>
            <ul class="mt-6 space-y-2 text-stone-700"><li>✓ Satış baskısı yok</li><li>✓ Excel listenizin ücretsiz aktarım ön raporu</li><li>✓ Sivas ve çevre illerde yerinde ziyaret imkânı</li></ul>
        </div>
        <form method="POST" action="{{ route('landing.demo') }}" data-demo-form class="card p-6 grid sm:grid-cols-2 gap-4" novalidate>
            @csrf
            @if ($errors->any())<div class="sm:col-span-2 rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800">{{ $errors->first() }}</div>@endif
            <div><label class="label" for="d-name">Ad soyad *</label><input id="d-name" name="name" class="input" required value="{{ old('name') }}" autocomplete="name"></div>
            <div><label class="label" for="d-company">Firma *</label><input id="d-company" name="company" class="input" required value="{{ old('company') }}" autocomplete="organization"></div>
            <div><label class="label" for="d-phone">Telefon *</label><input id="d-phone" name="phone" class="input" required value="{{ old('phone') }}" inputmode="tel" autocomplete="tel" placeholder="05xx xxx xx xx"></div>
            <div><label class="label" for="d-email">E-posta</label><input id="d-email" name="email" type="email" class="input" value="{{ old('email') }}" autocomplete="email"></div>
            <div><label class="label" for="d-city">İl *</label><input id="d-city" name="city" class="input" required value="{{ old('city', 'Sivas') }}"></div>
            <div><label class="label" for="d-fs">Saha satışçı sayısı</label><select id="d-fs" name="field_sales" class="input">@foreach (['' => 'Seçin', '0' => 'Yok', '1-2' => '1-2', '3-5' => '3-5', '6-10' => '6-10', '10+' => '10+'] as $v => $l)<option value="{{ $v }}" @selected(old('field_sales') === (string) $v)>{{ $l }}</option>@endforeach</select></div>
            <div class="sm:col-span-2"><label class="label" for="d-msg">Notunuz</label><textarea id="d-msg" name="message" class="input" rows="2">{{ old('message') }}</textarea></div>
            {{-- Bot tuzağı (görünmez) ve kampanya kaynağı (UTM, gclid) gizli alanları --}}
            <div class="hidden" aria-hidden="true"><label>Web sitesi <input name="website" tabindex="-1" autocomplete="off"></label></div>
            @foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'gclid', 'fbclid'] as $k)<input type="hidden" name="{{ $k }}" data-attr>@endforeach
            <label id="kvkk" class="sm:col-span-2 flex gap-2 text-xs text-stone-600"><input type="checkbox" name="kvkk" value="1" required @checked(old('kvkk'))>
                <span>Bilgilerimin demo planlaması amacıyla işlenmesine ilişkin aydınlatma metnini okudum. Bilgileriniz yalnızca sizinle iletişim için kullanılır, üçüncü kişilerle paylaşılmaz.</span></label>
            <button type="submit" class="btn-primary sm:col-span-2 justify-center py-3 text-base">Demo talebini gönder</button>
        </form>
    </div>
</section>
@endsection
