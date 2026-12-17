# Değerlendirme sonrası düzeltmeler (17.12.2026)

Değerlendirmede %100 iskonto ile bedelsiz satış yapılabildiği ve toplam 4 önemli hata olduğu bildirildi. Bildirilen hatayı düzelttikten sonra
benzer açıkları bulmak için tüm para, stok, yetki ve girdi akışlarını yeniden taradım. Bulunan her sorun için önce hatayı gösteren
bir test yazdım, sonra düzelttim. Testler 112'den 191'e çıktı (2.054 doğrulama); hepsi her push'ta MySQL 8.4 ve MariaDB 11.4 üzerinde çalışıyor.

## A. Hesap ve fiyat hataları

| # | Sorun | Gerçek hayattaki etkisi | Düzeltme | Test |
|---|---|---|---|---|
| 1 | **%100 iskonto ile bedelsiz satış** (bildirilen). Satır iskontosu %100, yüzde genel iskonto %100 veya satır toplamına eşit tutar iskontosu kabul ediliyordu. | Sıfır TL'lik fatura ve stok çıkışı; kayıt dışı mal çıkışına açık kapı | İskonto en fazla %99,99; fiyat > 0; siparişin ve her satırın matrahı > 0. Kural hem web/mobil doğrulamasında hem iş kuralı katmanında (ikisi birden) | `PricingRulesTest` (16 test) |
| 2 | **Satışçının iskontosuna sınır yoktu**; muhasebe fiyatı elle 0,01 TL'ye düşürerek de aynı sonuca ulaşabiliyordu | Patronun haberi olmadan kârsız satış | Liste fiyatına göre toplam indirim (satır + genel + elle fiyat) satışçıda %10, muhasebede %20'yi aşarsa sipariş **patron onayına** düşer (ortam değişkeniyle ayarlanır) | `test_satisci_yuzde_10_a_kadar...` |
| 3 | **Maliyetin altında satış fark edilmiyordu** | Zararına satış | İskontolar düşüldükten sonra maliyetin altına inen satır siparişi patron onayına düşürür; gerekçede ürün kodu yazar | `test_maliyet_alti_satis...` |
| 4 | **Risk hesabı sevk edilip faturalanmamış malı unutuyordu** | Mal müşteriye gitti, fatura kesilmedi: risk sıfır görünüyor, limit aşılıyor | Risk = bakiye + portföy çekleri + sevk edilmemiş kısım + sevk edilip faturalanmamış kısım | `test_sevk_edilmis_ama_faturalanmamis...` |
| 5 | **Karışık birimli siparişte kalan risk yanlıştı** (torba ve kg miktarları toplanıyordu) | 1 torba + 1.000 kg siparişte demir sevk edilince kalan risk 36 TL görünüyordu, doğrusu 360 TL | Kalan oran satır tutarına göre ağırlıklanıyor | `test_karisik_birimli_sipariste...` |
| 6 | **Bölünemeyen birimler bölünebiliyordu** | 1,5 torba, 2,3 adet; 50 kg'lık torbadan 25 kg satış (yarım torba) | Torba, adet, kova, kutu, paket, rulo, makara, boy: sipariş, sevk, transfer, sayım, mal kabul ve iadede tam sayı | `test_bolunemeyen_birimler...` |

## B. Eksik işlemler (gerçek müşteride ilk hafta gerekecek olanlar)

| # | Eksik | Etkisi | Eklenen |
|---|---|---|---|
| 7 | **Satış iadesi yoktu** | Hatalı fatura veya geri gelen mal düzeltilemiyordu | Faturadan iade: miktar faturadaki kalanı aşamaz, tutar oransal (tam iade faturayı kuruşu kuruşuna sıfırlar), mal depoya geri girer, cari alacaklanır; panel ve kârlılık net satışı gösterir |
| 8 | **Sipariş iptali yoktu** | Vazgeçilen sipariş riskte sonsuza dek kalıyordu | Gerekçeli iptal (patron, muhasebe); kısmi sevkte kalan kısım kapatılır, sevk edilen kısım faturalanabilir |
| 9 | **Ürün ekleme / fiyat değiştirme ekranı yoktu** | Yeni ürün ve zam girilemiyordu | Ürün kartı (fiyat > 0, KDV yalnız geçerli oranlar, benzersiz kod/barkod, ek birimler); hareketli ürünün temel birimi ve siparişte kullanılmış ek birimi değiştirilemez; her değişiklik işlem kaydında |
| 10 | **Mal kabul yoktu** | Stok yalnızca sayımla artabiliyordu | Depoya mal kabul (belge no zorunlu); birim alış fiyatı girilirse maliyet temel birime çevrilerek güncellenir |
| 11 | **Kullanıcı yönetimi ve parola değiştirme yoktu** | Müşteri kendi personelini ekleyemiyor, demo parolasıyla çalışıyordu | Patron kullanıcı ekler/pasif yapar/parola belirler; herkes kendi parolasını değiştirir (en az 10 karakter, harf + rakam). Pasif kullanıcının web oturumu ve mobil token'ı hemen geçersiz; son aktif patron kilitlenemez |

## C. Güvenlik ve veri bütünlüğü

| # | Sorun | Düzeltme |
|---|---|---|
| 12 | **Her deploy demo kullanıcılarının parolasını sıfırlıyordu** | Kurulum yalnızca eksik kullanıcıyı ekler, var olanın parolasına/rolüne/durumuna dokunmaz. Gerçek kurulumda `DEMO_USERS=0` + `ADMIN_EMAIL/ADMIN_PASSWORD` |
| 13 | **Aynı anda iki farklı siparişten aynı ürün sevk edilirse** stok iki kez satılabilirdi | Sevkte ürün satırı kilitlenir (transfer ve sayımdaki gibi) |
| 14 | Tedarikçi carisine **müşteri tahsilatı** girilebiliyordu; **ileri tarihli** tahsilat ve **aynı çekin iki kez** portföye girmesi mümkündü | Tahsilat yalnızca TL müşteri carisine, bugün veya öncesine; çek vadesi tahsilat tarihinden önce / 2 yıldan uzun olamaz; aynı banka + çek no tekrar girilemez |
| 15 | Aynı **EUR alış faturası** iki kez işlenebiliyordu | Tedarikçi + belge no tekrarına izin yok |
| 16 | Hareketi olan carinin **türü veya dövizi** değiştirilebiliyordu (geçmiş bakiye ve kur farkı bozulur) | Engellendi; EUR yalnızca tedarikçide |
| 17 | Tanımsız birim, satır toplamından büyük tutar iskontosu gibi girdiler **500 sunucu hatası** veriyordu | Hepsi anlaşılır Türkçe hata (web) / 422 (mobil) |
| 18 | Çok büyük miktar/fiyat **tamsayı taşmasına** açıktı | Miktar ≤ 1.000.000 birim, fiyat ≤ 10.000.000 TL |
| 19 | Açık unutulan oturum kapanmıyordu | 2 saat işlem yapılmayan oturum kapanır (`SESSION_IDLE_MINUTES`) |
| 20 | Bloke/pasif carinin bekleyen siparişi onaylanabiliyordu | Onay anında cari durumu yeniden kontrol edilir |

Ayrıca: stok yetersizken alınan siparişte ve bakiyeden fazla tahsilatta (avans) kullanıcı uyarılır; mobil uygulama aynı iskonto, tam sayı birim ve %10 uyarı kurallarını cihazda da gösterir.

## Yeni test yaklaşımı

- **Tarayıcı testi:** Uygulamadaki her sayfa, gerçek aktarım verisiyle, her rol ve oturumsuz açılır. Hiçbiri 500 vermez; yetki haritası izin veriyorsa 200, vermiyorsa 403.
- **Bozuk girdi testi:** Her form adresine boş, negatif, aşırı büyük, SQL enjeksiyonu, `<script>`, yanlış tipte dizi gibi 17 farklı girdi gönderilir (25 adres × 17 = 425 istek). Hiçbiri 500 vermez, geçersiz kayıt oluşmaz.
- **Muhasebe değişmezleri:** Her senaryodan sonra kontrol edilir: negatif stok yok; sıfır tutarlı sipariş/fatura yok; fatura toplamı = satırlarının toplamı = cariye yazılan tutar; iade, faturadaki miktarı aşamaz.
- **Kuruş testi:** İskontolu, iki KDV oranlı, tutar genel iskontolu bir fatura üç parçada iade edilir; iadelerin toplamı faturaya kuruşu kuruşuna eşittir.

## D. Canlıya hazırlık: tamamlanan eksikler

| # | Eksik | Eklenen | Test |
|---|---|---|---|
| 21 | **TL alış faturası yoktu** (tedarikçi borcu oluşmuyordu) | Tedarikçi alış faturası: KDV dahil alacak, isteğe bağlı stok girişi, maliyet güncellemesi (iskontolu, temel birim başına), aynı tedarikçi fatura no tekrarı engeli | `PurchaseAndReturnDocsTest` |
| 22 | **Tedarikçiye TL ödeme yoktu** | Nakit/havale/kart ödeme; fazla ödeme avans olarak uyarılır | aynı |
| 23 | **İade belgesi mevzuata uygun değildi** | Mükellef müşteri: onun düzenlediği iade faturasının numarası kaydedilir (tekrar girilemez). Mükellef olmayan: sistem gider pusulası numarası ve yazdırılabilir PDF üretir. (Satıcının iade e-Faturası kesmesi yanlış olacağı için yapılmadı.) | aynı |
| 24 | **Parolamı unuttum yoktu** | E-posta ile sıfırlama: 32 bayt rastgele anahtar, veritabanında yalnız özeti, 60 dk, tek kullanımlık; kayıtlı olmayan adres için de aynı yanıt; bağlantı Host başlığından değil `APP_URL`'den; sıfırlama mobil oturumları kapatır | `MailFlowsTest` |
| 25 | **Ekstre e-postayla gönderilemiyordu** | PDF ekli mutabakat e-postası; işlem kaydına yazılır | aynı |
| 26 | **Mobilde tahsilat yoktu** | Nakit/havale/kart/çek; çevrimdışı kuyruk; aynı tahsilat iki kez kaydedilmez | `MobilePaymentTest`, mobil `queue.test` |
| 27 | **Veri yedeği yoktu** | Patron parola teyidiyle tam SQL yedeği indirir (işlem kaydında); boş veritabanına geri yükleme testi otomatik | `BackupTest` |
| 28 | Kod içi PHP uyarıları (ör. tanımsız değişken) sessizce yanlış veri yazabilirdi | Uyarılar hataya çevrilir, işlem geri alınır; testler uyarıda da başarısız olur. **Bu kural yeni eklenen iade kodunda gerçek bir hatayı yakaladı.** | tüm testler |
| 30 | **Tedarikçiye kendi çekimizle ödeme yoktu** | Verilen çek: vade/no zorunlu, aynı no tekrar girilemez; "Verdiğimiz çekler" listesi, 30 gün içinde ödenecek tutar uyarısı; ödendi / karşılıksız kaldı (borç geri yazılır) | `PurchaseAndReturnDocsTest` |
| 31 | **Tedarikçiye iade yoktu** | Bizim İADE tipi e-Faturamız: tedarikçinin faturasına 16 haneli numarayla atıf (GİB kuralı IADEInvioceCheck-1), TEMELFATURA, GİB XSD'sine karşı otomatik doğrulanıyor; stok yetersizse iade edilemez; tam iade kuruşu kuruşuna sıfırlar | aynı |
| 32 | Tarayıcı önceki sayfa bilgisini (Referer) göndermezse hata mesajı ara yönlendirmede kayboluyordu | Mesaj bir sonraki sayfaya taşınır (son uçtan uca testte bulundu) | `SessionAndNoticeTest` |
| 29 | Bağımlılık güvenliği izlenmiyordu | Her push'ta `composer audit` (bilinen açık varsa derleme düşer); PHPMailer güvenli sürümde (7.5) | CI |

## Son kontrol: uçtan uca tarayıcı testi (17.12.2026)

Canlıdakiyle aynı aktarımla (284/11/17) kurulan temiz veritabanında gerçek tarayıcıyla 49 adım çalıştırıldı, hepsi geçti:
her rolde menüdeki tüm sayfalar; %100 iskonto / 0 TL fiyat / 1,5 torba reddi; satışçı %15 → patron onayı; onay, kısmi sevk, faturalama, SATIS XML;
kalan iptali; iade + gider pusulası PDF; çekle tahsilat; ürün kartı, mal kabul, alış faturası, kendi çekimizle ödeme, tedarikçiye iade + İADE XML;
kullanıcı oluşturma, parola değişimi, pasif yapınca oturumun kapanması; veri yedeği; URL ile yetkisiz erişim (403);
mobil senkron, sipariş ve tahsilatın tekrar gönderimde tek kayıt kalması; sonunda muhasebe değişmezleri. JavaScript hatası ve sunucu hatası (5xx) yok.

## Hâlâ yapılmayanlar (dürüst liste)

- e-Fatura imzası ve GİB'e gönderim: özel entegratör sözleşmesi gerektirir (XML hazır ve şemaya göre doğrulanıyor).
- E-posta için firmanın SMTP bilgileri girilmeli (girilene kadar ilgili ekranlar bunu açıkça söyler).
- Mobil uygulamanın Play Store imzası (firmanın anahtarıyla).
