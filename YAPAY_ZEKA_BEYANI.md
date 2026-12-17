# Yapay Zekâ Beyanı

Brifte istendiği gibi, hangi yapay zekâ aracını hangi iş için kullandığımı aşağıda açıkça yazıyorum.

## 1. Claude (Anthropic) – geliştirme ve doküman asistanı

Projenin büyük kısmını Claude ile birlikte, sohbet ederek ve ona komut çalıştırma yetkisi vererek yaptım.

| İş | Claude'un rolü | Benim rolüm |
|---|---|---|
| Framework'süz sürüm | Müşterinin Laravel istememesi üzerine (30.11.2026) uygulamayı saf PHP'ye taşıdı: yönlendirici, PDO katmanı, oturum/CSRF/yetki, şablonlar ve testler | Taşıma kararı ve kapsamı, Railway kurulumu, canlı kontrol |
| Brif ve Excel analizi | Excel'deki veri sorunlarını (mükerrer VKN, bozuk sayı/tarih biçimleri, %18 KDV, bilimsel gösterime dönmüş barkodlar vb.) çıkardı, plan önerdi | Teknoloji (Laravel + MySQL) ve kapsam kararları, belirsiz noktalarda varsayımların seçimi |
| Kod | Domain sınıfları, servisler, ekranlar, API, mobil uygulama, testler ve CI dosyalarını yazdı | Gereksinimlere uygunluğu kontrol ettim, canlıda denedim, hataları (ör. canlıda giriş, TCMB hafta sonu kuru, Gemini 503) bildirdim |
| Test ve doğrulama | 186 PHPUnit + 15 mobil test (her ekran × her rol taraması ve bozuk girdi testi dahil); UBL XML'ini GİB XSD'sine karşı doğrulama; MySQL ve MariaDB'de çalıştırma | Canlı sistemde rolleri, aktarımı, kur çekmeyi ve asistanı elle denedim |
| Canlıya alma | Laravel Cloud, sonra Railway (Docker) ayarlarını adım adım tarif etti | Hesapları açtım, ortam değişkenlerini (parola, API anahtarı) kendim girdim; gizli bilgiler yapay zekâyla paylaşılmadı |
| Pazarlama | Rakip ve fiyat araştırması (web araması, kaynaklı), plan, içerik takvimi, tasarımlar, broşür, e-posta metinleri; gerçek ekranlardan tanıtım videosunun otomatik kaydı | Ürün adı (Kalfa), sitenin yeri, GA4 kurulumu, son kontrol |
| Dokümanlar | README, 36. saat raporu taslağı, sunum notları | Gönderim ve son düzenleme |

Kodun ve kararların gerekçelerini sunumda satır satır açıklayabilecek şekilde notlar tuttum; her önemli karar (para birimi olarak kuruş, bakiyenin saklanmaması, stoğun irsaliyede düşmesi, mükerrer carilerin birleştirilmesi vb.) README'de ve kod içi yorumlarda gerekçesiyle yazılıdır.

## 2. Google Gemini – ürünün içindeki yapay zekâ asistanı

Patron ekranındaki **Yapay Zekâ Asistanı** Google Gemini API'sini kullanır (modül 09). Gemini'ye veritabanı erişimi verilmez: yalnızca beyaz listedeki 9 salt okunur raporu çağırabilir, sorgular `READ ONLY` transaction içinde çalışır. API anahtarı yalnızca sunucu ortam değişkenindedir.

## 3. Kullanılmayanlar

Kod veya içerik üretmek için başka bir yapay zekâ aracı (ChatGPT, Copilot vb.) kullanılmadı. Görsellerde yapay zekâ ile üretilmiş resim yoktur. Tasarımlar HTML ile hazırlandı; içlerindeki ekranlar uygulamanın gerçek ekran görüntüleridir (yalnızca saha uygulaması görseli temsili bir çizimdir). Tanıtım videosu uygulamanın (demo verisiyle) tarayıcıda otomatik ekran kaydıdır.
