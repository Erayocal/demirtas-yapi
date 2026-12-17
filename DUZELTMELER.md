# Değerlendirme sonrası düzeltmeler (17.12.2026)

Değerlendirmede %100 iskonto ile bedelsiz satış yapılabildiği ve toplam 4 önemli hata olduğu bildirildi. Bildirilen hatayı düzelttikten sonra
benzer açıkları bulmak için tüm para, stok, yetki ve girdi akışlarını yeniden taradım. Bulunan her sorun için önce hatayı gösteren
bir test yazdım, sonra düzelttim. Testler 112'den 166'ya çıktı (1.610 doğrulama); hepsi her push'ta MySQL 8.4 ve MariaDB 11.4 üzerinde çalışıyor.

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

## Hâlâ yapılmayanlar (dürüst liste)

- TL alış faturası (tedarikçi cari hesabı); mal kabul stoğu ve maliyeti günceller ama tedarikçiye borç yazmaz.
- İade belgesinin e-Fatura (İADE tipi) XML'i; e-Fatura imzası ve GİB'e gönderim (entegratör).
- Parola sıfırlama e-postası (patron ekrandan yeni parola verir).
