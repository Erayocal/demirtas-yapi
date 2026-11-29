# Demirtaş Yapı Market – Ön Muhasebe, Stok ve Saha Satış Sistemi

72 saatlik aday projesi. Laravel 13 (PHP 8.3+) + MySQL 8.4 web uygulaması, çevrimdışı çalışan Android saha uygulaması (Expo / React Native) ve ürünün tanıtım sitesi (**Kalfa**).

| | |
|---|---|
| Canlı sistem | https://demirtas-yapi-production-56cefb.laravel.cloud/login |
| Tanıtım sitesi | https://demirtas-yapi-production-56cefb.laravel.cloud/ |
| Android APK | [demirtas-saha.apk](https://github.com/Erayocal/demirtas-yapi/releases/download/apk-latest/demirtas-saha.apk) (GitHub Actions her `main` push'unda derler) |
| Aktarım raporu | Canlıda **Aktarım Raporu** ekranı → "Excel olarak indir" |
| Testler | 97 PHPUnit testi (SQLite + MySQL, PHP 8.3/8.4) + 11 mobil test (Vitest), her push'ta GitHub Actions |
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

Gereksinimler: PHP 8.3+, Composer, Node 20+. Veritabanı varsayılan olarak SQLite'tır; MySQL için `.env` içinde `DB_CONNECTION=mysql` ayarlanır.

```bash
git clone https://github.com/Erayocal/demirtas-yapi.git && cd demirtas-yapi
composer install
npm install && npm run build
cp .env.example .env && php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan demirtas:setup          # 7 kullanıcı + eski Excel'in aktarımı (yalnızca ilk çalıştırmada)
php artisan db:seed --class=DemoActivitySeeder   # (isteğe bağlı) son 60 günün örnek satış/tahsilat hareketleri – yalnızca yerel
php artisan serve
```

`DEMO_PASSWORD` boşsa yerel parola `Demirtas!2026` olur.

| Ortam değişkeni | Açıklama |
|---|---|
| `DEMO_PASSWORD` | Deneme kullanıcılarının parolası |
| `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_FALLBACK_MODELS` | Yapay zekâ asistanı (Google Gemini). Anahtar yoksa asistan kibar bir hata verir, gerisi çalışır |
| `FX_RATE_TYPE` | TCMB kur tipi: `selling` (döviz satış, varsayılan) veya `buying` |
| `GA4_MEASUREMENT_ID`, `META_PIXEL_ID` | Tanıtım sitesi ölçümü (boşsa yüklenmez) |

**Eski verinin aktarımı (tekrar çalıştırılabilir):**

```bash
php artisan demirtas:import database/data/demirtas_eski_kayitlar.xlsx [--eur-rate=50.3765]
```

**Testler:** `php artisan test` · Mobil: `cd mobile && npm test`

**Canlı (Laravel Cloud, Frankfurt):** `main` dalına push → otomatik deploy. Deploy komutu: `php artisan migrate --force && php artisan demirtas:setup`. HTTPS, HSTS ve güvenlik başlıkları açık.

**Mobil:** `cd mobile && npm install && npx expo start`. API adresi `mobile/app.json → extra.apiUrl`. APK, `.github/workflows/android-apk.yml` ile derlenip `apk-latest` sürümüne yüklenir.

---

## Mimari

```
app/Domain/      Framework'ten bağımsız iş kuralları (saf PHP, veritabanısız test edilir)
  Support/       Money (kuruş), Quantity (milli-birim), TrNumber/TrDate (dağınık Türkçe sayı ve tarih), TaxId (VKN/TCKN)
  Sales/         InvoiceCalculator – iskonto, genel iskonto dağıtımı, KDV
  Receivables/   AgingCalculator – FIFO yaşlandırma
  Stock/         UnitConverter – torba/ton/kg/palet çevrimi
  Import/        XlsxReader, CariImportPlanner, ProductImportPlanner – eski Excel'in temizlenmesi
app/Services/    Veritabanına yazan işlemler; her biri tek transaction
  SalesService, StockService, RiskService, ReceivablesService, DashboardService,
  LegacyImportService, ExchangeRateService (TCMB), FxService (EUR), EInvoice/UblTrBuilder, Assistant/*
app/Support/Permissions.php   Rol → yetki haritası (tek kaynak)
mobile/          Expo / React Native saha uygulaması
```

### Temel kararlar

1. **Para kuruş olarak tamsayı, miktar milli-birim (×1000) olarak tamsayı tutulur.** Float yuvarlama hatası yok; ticari yuvarlama (yarım yukarı) tek yerde (`Money::divRound`).
2. **Bakiye ve stok hiçbir yerde saklanmaz, her zaman hareketlerin toplamıdır.** Cari bakiye = `account_transactions` toplamı, stok = `stock_movements` toplamı. Bakiye ile hareketler çelişemez; geçmiş tarihli bakiye/stok sorgusu bedavadır.
3. **Fatura hesabı:** brüt → satır iskontosu → satır net → genel iskonto (KDV'den önce, satırlara net tutarları oranında, kuruşlar en büyük kalan yöntemiyle dağıtılır) → matrah → KDV (satır bazında yuvarlanır, oran bazında toplanır). Kısmi faturalarda KDV her faturada kendi matrahından hesaplanır; bu yüzden fatura toplamları sipariş tahmininden kuruş farklı olabilir (VUK'a uygun, testli).
4. **Belge akışı:** Sipariş → (risk kontrolü / patron onayı) → İrsaliye (**stok burada düşer**) → Fatura (**cari burada borçlanır**, vade = fatura tarihi + cari vade günü) → Tahsilat (nakit, havale, kart, çek). "Kalanı sevk et + faturala" kalan miktarı önce irsaliyeler, sonra faturalar; stok iki kez düşmez. Negatif stoka sevk edilemez.
5. **Risk** = bakiye + portföydeki tahsil edilmemiş çekler + onaylı açık siparişlerin kalan tutarı. Limiti aşan sipariş ve peşin çalışılan carinin siparişi patron onayına düşer; konkordatodaki cariye satış tamamen kapalıdır.
6. **Yaşlandırma:** Tahsilatlar en eski vadeli borçtan düşülür (FIFO). Dilimler: vadesi gelmemiş, 0–30, 31–60, 61–90, 90+ gün (vade tarihine göre).
7. **Belge numaraları** satır kilitli sayaçla (`SELECT … FOR UPDATE`) üretilir; e-Fatura numarası GİB biçimindedir (`DMR2026000000001`).
8. **Çift kayıt koruması:** Web ve mobil siparişler cihazda üretilen `client_uuid` ile gelir; aynı sipariş ikinci kez gönderilirse yenisi açılmaz.
9. **Güvenlik:** Her route `can:` yetkisiyle korunur (menüde gizlemek yetmez, URL elle yazılsa da 403). Satışçı yalnızca kendi carilerini görür. Giriş denemesi sınırı, CSRF, Blade kaçışlama, CSP/HSTS/X-Frame başlıkları. Tüm değişiklikler eski/yeni değerleriyle **değiştirilemez işlem kaydına** (`audit_logs`) yazılır.
10. **Döviz (EUR):** Alış faturası ve ödemeler TCMB kuruyla (varsayılan döviz satış, ayarlanabilir) TL'ye çevrilir; tarihli arşiv adresi kullanılır, tatil/hafta sonunda önceki iş gününe düşülür, kurlar önbelleğe alınır. Ödeme, açık döviz borçlarını FIFO kapatır; kur farkı otomatik ayrı satır olarak yazılır.
11. **e-Fatura:** UBL-TR 1.2 XML, GİB XSD şemasına karşı her CI çalışmasında doğrulanır. İskontolar satır `AllowanceCharge` içindedir. İmza (mali mühür) entegratör tarafından eklenecek şekilde işaretli yer tutucu bırakıldı.
12. **Yapay zekâ asistanı (salt okunur):** Gemini'ye veritabanı erişimi verilmez; yalnızca beyaz listedeki 9 okuma fonksiyonunu çağırabilir (en borçlu müşteriler, yaşlandırma, satış karşılaştırma, kritik stok, nakit tahmini vb.). Bu fonksiyonlar ayrı bağlantıda `READ ONLY` transaction içinde çalışır. Yalnızca patron kullanır, dakikada 10 istek sınırı vardır.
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

## Bitmeyen / yarım kalan kısımlar

Dürüst liste; her biri için ne yapılacağı da yazılı.

- **e-Fatura gönderimi ve imza:** XML üretiliyor ve şemaya göre doğrulanıyor, ancak mali mühür imzası ve entegratöre (GİB) gönderim yok (brifte gönderim beklenmiyordu). Alıcının e-Fatura mükellefi olup olmadığı sorgulanmıyor; mükellef değilse gerçekte e-Arşiv kesilmeli.
- **GİB şematron kuralları otomatik çalıştırılmıyor:** XSD doğrulaması CI'da otomatik; şematron kuralları `.sch` dosyasından tek tek okunarak elle kontrol edildi (ortamım dışarıdan indirilen XSLT'yi çalıştırmaya izin vermedi).
- **TL alış faturası, iade ve iade faturası yok.** Stok girişi açılış, sayım ve depo transferiyle yapılıyor; alış tarafı yalnızca EUR tedarikçi faturası olarak var.
- **Kullanıcı yönetimi ekranı yok** (`users.manage` yetkisi tanımlı, ekran yapılmadı). Kullanıcılar `demirtas:setup` ile oluşturuluyor. Parola sıfırlama da yok.
- **Ekstre e-postayla gönderilmiyor**, PDF olarak indiriliyor.
- **Mobil uygulama:** Yalnızca Android, debug anahtarıyla imzalı (Play Store için ayrı keystore gerekir). Mobilde tahsilat girişi yok; sipariş, müşteri bakiyesi ve limit görüntüleme var. Gerçek cihaz testi sınırlı yapıldı.
- **Meta Pixel kimliği girilmedi:** Kod hazır ve çerez onayından sonra yükleniyor; firma kendi Meta Business hesabının kimliğini `META_PIXEL_ID` olarak girince aktifleşir. GA4 aktif.
- **Performans:** Bakiye/stok her seferinde hareketlerden hesaplanıyor; bu veri hacminde anlık. Yüz binlerce harekette dönem sonu özet tablosu eklenmeli.
- **Canlı uygulama kullanılmadığında uykuya geçiyor** (maliyet tercihi); ilk istek birkaç saniye sürebilir.
