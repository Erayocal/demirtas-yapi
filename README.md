# Demirtaş Yapı Market – Ön Muhasebe, Stok ve Saha Satış Sistemi

72 saatlik aday projesi. **Framework kullanılmadan, saf PHP 8.3 + MySQL** ile yazılmış web uygulaması, çevrimdışı çalışan Android saha uygulaması (Expo / React Native) ve ürünün tanıtım sitesi (**Kalfa**).

> **Not (müşteri talebi, 30.11.2026):** İlk teslim Laravel ile yapılmıştı. Müşteri Laravel kullanılmamasını istedi; uygulama aynı gün framework'süz PHP'ye taşındı. İş kuralları baştan framework'ten bağımsız yazıldığı için (`src/Domain`) hesaplar ve aktarım hiç değişmeden taşındı, sonuçlar birebir aynı. Laravel sürümü karşılaştırma için `laravel` dalında duruyor.

| | |
|---|---|
| Canlı sistem | https://demirtas-yapi-production.up.railway.app/login |
| Tanıtım sitesi | https://demirtas-yapi-production.up.railway.app/ |
| Değerlendirme sonrası düzeltmeler | [DUZELTMELER.md](DUZELTMELER.md) (17.12.2026) |
| Android APK | [demirtas-saha.apk](https://github.com/Erayocal/demirtas-yapi/releases/download/apk-latest/demirtas-saha.apk) (GitHub Actions derler) |
| Aktarım raporu | Canlıda **Aktarım Raporu** ekranı → "Excel olarak indir" |
| Testler | 190 PHPUnit testi, 2.044 doğrulama (PHP 8.3/8.4 × MySQL 8.4/MariaDB 11.4; her ekran × her rol taraması ve her form adresine bozuk girdi testi dahil) + 15 mobil test (Vitest) + TypeScript ve bağımlılık güvenlik taraması, her push'ta GitHub Actions |
| Yapay zekâ beyanı | [YAPAY_ZEKA_BEYANI.md](YAPAY_ZEKA_BEYANI.md) |

## Deneme kullanıcıları

Parola teslim e-postasındadır (repoda tutulmaz; canlıda `DEMO_PASSWORD` ortam değişkeninden gelir).

| Rol | Kullanıcı | Görebildikleri |
|---|---|---|
| Patron | patron@demirtas.test | Her şey: panel, onaylar, yapay zekâ asistanı, işlem kaydı |
| Muhasebe | muhasebe@demirtas.test | Cariler, faturalar, tahsilat, çekler, yaşlandırma, kurlar, aktarım |
| Depo | depo@demirtas.test | Siparişler (salt sevk), stok, transfer, sayım, kritik stok |
| Satışçı | emre@, mehmet@, serkan@, ahmet@demirtas.test | Yalnızca kendi carileri ve siparişleri; fiyat değiştiremez |

Mobil uygulamaya satışçı kullanıcılarıyla giriş yapılır.

---

## Kurulum (yerel)

Gereksinimler: PHP 8.3+ (pdo_mysql, zip, mbstring, curl, intl, gd), Composer, MySQL 8 veya MariaDB 10.6+.
Composer yalnızca sınıf yükleme ve iki kütüphane için kullanılır: **PhpSpreadsheet** (aktarım raporu Excel'i) ve **Dompdf** (ekstre PDF'i). Framework yoktur.

```bash
git clone https://github.com/Erayocal/demirtas-yapi.git && cd demirtas-yapi
composer install
cp .env.example .env                 # DB_* değerlerini girin (veya DATABASE_URL=mysql://kullanici:parola@sunucu:3306/veritabani)
php bin/console setup                # tablolar + 7 deneme kullanıcısı + eski Excel'in aktarımı (yalnızca ilk kez)
php bin/console demo-activity        # (isteğe bağlı, yalnızca yerel) son 5 haftanın örnek satış/tahsilat hareketleri
php -S 127.0.0.1:8000 -t public public/index.php
```

`DEMO_PASSWORD` boşsa yerel parola `Demirtas!2026` olur. Derlenmiş CSS/JS (`public/assets`) depoda olduğu için sunucuda Node.js gerekmez; tasarımı değiştirmek için `npm install && npm run build`.

| Ortam değişkeni | Açıklama |
|---|---|
| `DATABASE_URL` veya `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Veritabanı |
| `APP_ENV` | `production` (HSTS + CSP açık, hata ayrıntısı gizli) / `local` |
| `DEMO_PASSWORD` | Deneme kullanıcılarının parolası |
| `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_FALLBACK_MODELS` | Yapay zekâ asistanı (Google Gemini). Anahtar yoksa asistan kibar bir hata verir, gerisi çalışır |
| `ASSISTANT_DB_USERNAME`, `ASSISTANT_DB_PASSWORD` | İsteğe bağlı: asistan için yalnızca SELECT yetkili veritabanı kullanıcısı |
| `FX_RATE_TYPE` | TCMB kur tipi: `selling` (döviz satış, varsayılan) veya `buying` |
| `MAX_DISCOUNT_SATISCI`, `MAX_DISCOUNT_MUHASEBE` | Onaysız verilebilecek toplam indirim % (varsayılan 10 / 20); aşan sipariş patron onayına düşer |
| `SESSION_IDLE_MINUTES` | Boşta kalan oturumun kapanma süresi (varsayılan 120 dk) |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM`, `MAIL_FROM_NAME` | SMTP (parolamı unuttum, ekstre gönderimi). Boşsa bu iki özellik kapalı |
| `DEMO_USERS`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `ADMIN_NAME` | Gerçek müşteri kurulumunda `DEMO_USERS=0`: demo kullanıcıları oluşmaz, yalnızca ilk patron (`ADMIN_*`) açılır. Kurulum var olan kullanıcının parolasını asla ezmez |
| `GA4_MEASUREMENT_ID`, `META_PIXEL_ID` | Tanıtım sitesi ölçümü (boşsa yüklenmez) |

**Eski verinin aktarımı (tekrar çalıştırılabilir):**

```bash
php bin/console import database/data/demirtas_eski_kayitlar.xlsx [--eur-rate=50.3765] [--report=aktarim_raporu.xlsx]
```

**Testler:** `vendor/bin/phpunit` (boş bir test veritabanı oluşturur; bağlantı `phpunit.xml` veya `DB_*` ortam değişkenleriyle) · Mobil: `cd mobile && npx vitest run`

**Canlı (Railway, Docker):** `Dockerfile` PHP 8.3 + Apache imajı kurar, belge kökü yalnızca `public/`. Her açılışta `php bin/console setup` çalışır (tekrar çalıştırılabilir: tablolar `IF NOT EXISTS`, aktarım yalnızca ilk kez). Sağlık kontrolü: `/up`.

**Mobil:** `cd mobile && npm install && npx expo start`. API adresi `mobile/app.json → extra.apiUrl`. APK, `.github/workflows/android-apk.yml` ile derlenip `apk-latest` sürümüne yüklenir.

---

## Mimari

```
public/index.php     Tek giriş noktası (front controller); public/ dışındaki hiçbir dosya web'den erişilemez
src/
  Core/              Kendi küçük altyapımız (framework yerine, ~900 satır):
                     Router (route + ara katman: auth, can:yetki, throttle, api), Db (PDO, hazırlanmış ifadeler,
                     iç içe transaction, işlem kaydı), Session, Auth (oturum + mobil token), Csrf, Validator,
                     View (sade PHP şablonları, e() ile kaçışlama), RateLimiter, Paginator, Kernel (hata yönetimi)
  Domain/            İş kuralları; saf PHP, veritabanısız test edilir (Laravel sürümünden DEĞİŞMEDEN taşındı)
    Support/         Money (kuruş), Quantity (milli-birim), TrNumber/TrDate (dağınık Türkçe sayı ve tarih), TaxId (VKN/TCKN)
    Sales/           InvoiceCalculator – iskonto, genel iskonto dağıtımı, KDV
    Receivables/     AgingCalculator – FIFO yaşlandırma
    Stock/           UnitConverter – torba/ton/kg/palet çevrimi
    Import/          XlsxReader, CariImportPlanner, ProductImportPlanner – eski Excel'in temizlenmesi
  Services/          Veritabanına yazan işlemler, her biri tek transaction (açık SQL ile):
                     SalesService, StockService, RiskService, ReceivablesService, DashboardService,
                     LegacyImportService, ExchangeRateService (TCMB), FxService (EUR), EInvoice/UblTrBuilder, Assistant/*
  Controllers/       İstek → doğrulama → servis → yanıt
  Support/           Permissions (rol → yetki haritası, tek kaynak), Fmt, Company, Seeder
  routes.php         Tüm adresler ve her birinin yetkisi tek dosyada
templates/           Sade PHP şablonları
database/schema.sql  MySQL şeması (tablolar, anahtarlar, yabancı anahtarlar); audit_triggers.sql
bin/console          setup / import / demo-activity
mobile/              Expo / React Native saha uygulaması
```

**Neden framework'süz de güvenli:** Laravel'in hazır verdiği korumalar burada açıkça yazıldı ve testlerle doğrulandı:
SQL injection → yalnızca hazırlanmış ifade (`Db::run`, tablo/sütun adları beyaz listeyle); XSS → şablonlarda her çıktı `e()`;
CSRF → oturuma bağlı token, `hash_equals`; oturum → HttpOnly + SameSite + HTTPS'te Secure, girişte kimlik yenilenir;
parola → bcrypt, kullanıcı yoksa da hash doğrulanır (zamanlama farkı olmasın); giriş/form/asistan/mobil → istek sınırı;
mobil token → veritabanında yalnızca SHA-256 özeti; güvenlik başlıkları → CSP, HSTS, X-Frame-Options, nosniff.

### Temel kararlar

1. **Para kuruş olarak tamsayı, miktar milli-birim (×1000) olarak tamsayı tutulur.** Float yuvarlama hatası yok; ticari yuvarlama (yarım yukarı) tek yerde (`Money::divRound`).
2. **Bakiye ve stok hiçbir yerde saklanmaz, her zaman hareketlerin toplamıdır.** Cari bakiye = `account_transactions` toplamı, stok = `stock_movements` toplamı. Bakiye ile hareketler çelişemez; geçmiş tarihli bakiye/stok sorgusu bedavadır.
3. **Fatura hesabı:** brüt → satır iskontosu → satır net → genel iskonto (KDV'den önce, satırlara net tutarları oranında, kuruşlar en büyük kalan yöntemiyle dağıtılır) → matrah → KDV (satır bazında yuvarlanır, oran bazında toplanır). Kısmi faturalarda KDV her faturada kendi matrahından hesaplanır; bu yüzden fatura toplamları sipariş tahmininden kuruş farklı olabilir (VUK'a uygun, testli).
4. **Belge akışı:** Sipariş → (risk kontrolü / patron onayı) → İrsaliye (**stok burada düşer**) → Fatura (**cari burada borçlanır**, vade = fatura tarihi + cari vade günü) → Tahsilat (nakit, havale, kart, çek). "Kalanı sevk et + faturala" kalan miktarı önce irsaliyeler, sonra faturalar; stok iki kez düşmez. Negatif stoka sevk edilemez.
5. **Risk** = bakiye + portföydeki tahsil edilmemiş çekler + onaylı siparişlerin sevk edilmemiş kısmı + sevk edilip henüz faturalanmamış kısım (kalan oran satır tutarına göre ağırlıklanır). Limiti aşan sipariş ve peşin çalışılan carinin siparişi patron onayına düşer; konkordatodaki cariye satış tamamen kapalıdır.
5a. **Fiyat ve iskonto kuralları:** İskonto (satır ve genel) en fazla %99,99; fiyat sıfır olamaz; sipariş ve her satırın matrahı sıfırdan büyük olmalı (bedelsiz satış yapılamaz). Liste fiyatına göre toplam indirim (satır + genel iskonto + elle düşürülen fiyat) satışçıda %10'u (`MAX_DISCOUNT_SATISCI`), muhasebede %20'yi (`MAX_DISCOUNT_MUHASEBE`) aşarsa veya bir satır maliyetin altına inerse sipariş **patron onayına düşer**. Torba, adet gibi bölünemeyen birimlerde kesirli miktar (ve yarım torbaya denk gelen kg) girilemez.
5c. **Alış tarafı (TL):** Tedarikçi alış faturası tedarikçiyi KDV dahil toplam kadar alacaklandırır, malı seçilen depoya alır (veya "Mal kabul" ile önceden alındıysa stoğa dokunmaz) ve ürün maliyetini iskontolu alış fiyatına günceller; aynı tedarikçi fatura numarası iki kez işlenemez. Tedarikçiye nakit/havale/kart veya **kendi çekimizle** ödeme borcu kapatır; verdiğimiz çekler ayrı listede, 30 günlük ödenecek tutar uyarısıyla izlenir (ödendi / karşılıksız kaldı). **Tedarikçiye iade**: bizim e-Fatura serimizden İADE tipi fatura, tedarikçinin faturasına 16 haneli numarayla atıf (GİB kuralı), stok düşer, borcumuz azalır. EUR tedarikçi ayrı (kur farkıyla).
5d. **İade belgesi (mevzuata uygun):** Vergi mükellefi müşteri iade faturasını kendisi düzenler, sistem numarasını kaydeder (aynı numara iki kez girilemez). Mükellef olmayan kişiden iade alınırsa sistem **gider pusulası** numarası verir ve yazdırılıp imzalatılacak PDF'ini üretir. Satıcının "iade e-Faturası" kesmesi doğru olmadığı için yapılmaz.
5e. **Sahada tahsilat (mobil):** Satışçı kendi carisinden nakit/havale/kart/çek tahsilatı alır; internet yoksa cihazda bekler. Aynı tahsilat iki kez kaydedilmez (`client_uuid`); tarih sunucu günüdür.
5b. **İptal ve iade:** Siparişin sevk edilmemiş kısmı gerekçeyle iptal edilir (riskten düşer). Faturalı satışın iadesi ayrı iade belgesiyle yapılır: miktar faturadaki kalanı aşamaz, tutar orijinal satırdan oransal alınır (tam iade faturayı kuruşu kuruşuna sıfırlar), mal seçilen depoya geri girer, cari alacaklanır; panel ve kârlılık net satışı gösterir.
6. **Yaşlandırma:** Tahsilatlar en eski vadeli borçtan düşülür (FIFO). Dilimler: vadesi gelmemiş, 0–30, 31–60, 61–90, 90+ gün (vade tarihine göre).
7. **Belge numaraları** satır kilitli sayaçla (`SELECT … FOR UPDATE`) üretilir; e-Fatura numarası GİB biçimindedir (`DMR2026000000001`).
8. **Çift kayıt koruması:** Web ve mobil siparişler cihazda üretilen `client_uuid` ile gelir; aynı sipariş ikinci kez gönderilirse yenisi açılmaz.
9. **Güvenlik:** Her route `can:` yetkisiyle korunur (`src/routes.php`) (menüde gizlemek yetmez, URL elle yazılsa da 403). Satışçı yalnızca kendi carilerini görür. Giriş denemesi sınırı, CSRF, Blade kaçışlama, CSP/HSTS/X-Frame başlıkları. Tüm değişiklikler eski/yeni değerleriyle **değiştirilemez işlem kaydına** (`audit_logs`) yazılır; veritabanı tetikleyicisi de değiştirme/silmeyi reddeder.
10. **Döviz (EUR):** Alış faturası ve ödemeler TCMB kuruyla (varsayılan döviz satış, ayarlanabilir) TL'ye çevrilir; tarihli arşiv adresi kullanılır, tatil/hafta sonunda önceki iş gününe düşülür, kurlar önbelleğe alınır. Ödeme, açık döviz borçlarını FIFO kapatır; kur farkı otomatik ayrı satır olarak yazılır. TCMB sitesi bazı yurt dışı sunuculardan erişimi kısıtlayabildiği için (Railway'de görüldü) **Kurlar** ekranında yetkili kullanıcı o günün resmi kurunu elle girebilir (kaynak `MANUEL`, işlem kaydına yazılır); açılış için gereken 31.12.2025 kuru kurulumda sabit olarak eklenir.
11. **e-Fatura:** UBL-TR 1.2 XML, GİB XSD şemasına karşı her CI çalışmasında doğrulanır. İskontolar satır `AllowanceCharge` içindedir. İmza (mali mühür) entegratör tarafından eklenecek şekilde işaretli yer tutucu bırakıldı.
12. **Yapay zekâ asistanı (salt okunur):** Gemini'ye veritabanı erişimi verilmez; yalnızca beyaz listedeki 9 okuma fonksiyonunu çağırabilir (en borçlu müşteriler, yaşlandırma, satış karşılaştırma, kritik stok, nakit tahmini vb.). Bu fonksiyonlar ayrı bir veritabanı bağlantısında `READ ONLY` transaction içinde çalışır (MySQL'de silme denemesinin reddedildiği testli). Yalnızca patron kullanır, dakikada 10 istek sınırı vardır.
13. **Mobil çevrimdışı:** Müşteri ve ürün listesi cihazda önbelleklenir, siparişler kuyruğa yazılır, bağlantı gelince otomatik gönderilir; token güvenli depoda (Secure Store) tutulur.

---

## Varsayımlar

Brif belirsiz kaldığında aşağıdaki varsayımlar yapıldı ve 36. saat raporunda firmaya iletildi. Hepsi kodda tek bir yerden değiştirilebilir.

**Veri aktarımı** (aktarım raporunda da yazar):
- Açılış bakiyeleri ve stoklar 31.12.2025 tarihli tek açılış hareketi olarak yazıldı; yaşlandırmada bu tarih vade kabul edildi.
- Aynı VKN/TCKN = aynı firma. Mükerrer kartlar birleştirildi; bakiyeleri silinmeden ana karta ayrı satır olarak eklendi (muhasebe çift kayıt olup olmadığını teyit etmeli).
- VKN'si olmayan ama ismi benzeyen kartlar otomatik birleştirilmedi, yalnızca uyarı verildi.
- Excel'in baştaki sıfırı sildiği VKN'ler (hücre sayı tipindeyse ve sıfır eklenince kontrol hanesi tutuyorsa) düzeltildi; metin olarak yanlış yazılmışlara dokunulmadı.
- Risk limiti boş olan müşteriye limit 0 verildi (siparişleri patron onayına düşer); "limitsiz" yazanlar limitsiz.
- B/A boşsa müşteri borçlu, tedarikçi alacaklı kabul edildi; negatif tutarlar ters yönde kaydedildi.
- "?" ve "yaklaşık 15 bin" gibi kesin olmayan bakiyeler aktarılmadı; kart açıldı, bakiye muhasebe tarafından girilmeli.
- KDV %18 → %20, %8 → %10 (10.07.2023 oran değişikliği). "KDV dahil" yazan fiyatlar KDV hariçe çevrildi.
- Negatif, "sayılacak" veya okunamayan stoklar 0 ile açıldı ve sayım listesine alındı.
- Çakışan stok kodlarında kod, kategorisi kod önekiyle uyan üründe kaldı; diğerine yeni kod verildi. Yeni kodlar mevcut en büyük numaradan devam eder.
- EUR bakiyeler TCMB 31.12.2025 döviz satış kuruyla TL'ye çevrildi; döviz tutarı ayrıca saklandı.
- Ayrılan satışçı ("Hakan Bey") cariye atanmadı.

**İş kuralları:**
- Stok faturada değil irsaliyede (mal depodan çıktığında) düşer; fatura kesildiğinde stok her durumda düşmüş olur.
- Varsayılan vade 30 gün (cari kartından değişir).
- Satışçı liste fiyatını değiştiremez, iskonto girebilir; patron ve muhasebe fiyat değiştirebilir.
- Portföydeki çek vadesinde tahsil edilene kadar risk sayılır; karşılıksız çek cariyi yeniden borçlandırır.
- Firma bilgileri (unvan, VKN 1234567808) hayalidir: `config/company.php`.

---

## Gerçek müşteride canlıya alma kontrol listesi

1. **Sunucu bölgesi:** Türkiye'ye yakın bölge (ör. Railway EU West / Amsterdam) veya yurt içi sunucu: hem hız hem TCMB erişimi hem KVKK (yurt dışına veri aktarımı değerlendirmesi) için.
2. **Ortam değişkenleri:** `APP_ENV=production`, `APP_URL` (parola sıfırlama bağlantıları buradan kurulur), `DEMO_USERS=0` + `ADMIN_EMAIL/ADMIN_PASSWORD` (ilk girişten sonra parola değiştirilir), `MAIL_*`, gerçek firma bilgileri (`COMPANY_*`), iskonto sınırları.
3. **Yedek:** Barındırmanın otomatik veritabanı yedeği açık; ayrıca patron haftalık **Veri Yedeği** indirir (parola teyitli, işlem kaydında). Geri yükleme testi `BackupTest` ile otomatik doğrulanıyor.
4. **Ücretli plan:** Deneme planı yerine ücretli plan (uyku modu ve kota yok).
5. **e-Fatura:** Bir özel entegratörle sözleşme; UBL XML'i hazır, imza ve gönderim entegratör API'si ile bağlanır.
6. **Mobil:** Firmanın kendi Android imza anahtarı ile derleme; APK şirket içi dağıtılır.
7. **Kullanıcılar:** Her çalışan kendi hesabıyla; ortak hesap yok (işlem kaydı kişiye bağlı).

## Bitmeyen / yarım kalan kısımlar

Dürüst liste; her biri için ne yapılacağı da yazılı.

- **e-Fatura gönderimi ve imza:** XML üretiliyor ve şemaya göre doğrulanıyor, ancak mali mühür imzası ve entegratöre (GİB) gönderim yok (brifte gönderim beklenmiyordu). Alıcının e-Fatura mükellefi olup olmadığı sorgulanmıyor; mükellef değilse gerçekte e-Arşiv kesilmeli.
- **GİB şematron kuralları otomatik çalıştırılmıyor:** XSD doğrulaması CI'da otomatik; şematron kuralları `.sch` dosyasından tek tek okunarak elle kontrol edildi (ortamım dışarıdan indirilen XSLT'yi çalıştırmaya izin vermedi).
- **E-posta sunucusu firmaya ait olmalı:** Parolamı unuttum ve ekstre gönderimi hazır, ama `MAIL_*` ayarları girilene kadar kapalıdır (ekranlar bunu açıkça söyler; parola patron tarafından yenilenebilir).
- **Mobil uygulama:** Yalnızca Android, debug anahtarıyla imzalı (Play Store için firmanın kendi keystore'u gerekir; şirket içi APK dağıtımı için yeterli). Sipariş, tahsilat, bakiye ve limit var. Gerçek cihaz testi sınırlı yapıldı.
- **Meta Pixel kimliği girilmedi:** Kod hazır ve çerez onayından sonra yükleniyor; firma kendi Meta Business hesabının kimliğini `META_PIXEL_ID` olarak girince aktifleşir. GA4 aktif.
- **Performans:** Bakiye/stok her seferinde hareketlerden hesaplanıyor; bu veri hacminde anlık. Yüz binlerce harekette dönem sonu özet tablosu eklenmeli.
- **Framework'süz altyapının sınırları:** Yönlendirici, doğrulayıcı ve şablon katmanı bu projenin ihtiyacı kadar yazıldı (ör. veritabanı göçü (migration) aracı yok; şema `database/schema.sql` ile tek dosyada, değişiklikler `ALTER TABLE` ile elle eklenir).
- **Barındırma:** Railway deneme planında çalışıyor (değerlendirme süresince yeterli); kalıcı kullanımda ücretli plan veya kendi sunucu gerekir.
