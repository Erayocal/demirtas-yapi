<?php

/*
| Her route sunucu tarafında "can:<yetki>" ile korunur (yetki haritası: src/Support/Permissions.php).
| Yetkisiz kullanıcı menüde görmez; URL'yi elle yazarsa 403 alır.
*/

use App\Controllers\AccountController;
use App\Controllers\Api\MobileController;
use App\Controllers\AssistantController;
use App\Controllers\AuditController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\FxController;
use App\Controllers\ImportController;
use App\Controllers\InvoiceController;
use App\Controllers\LandingController;
use App\Controllers\OrderController;
use App\Controllers\PasswordResetController;
use App\Controllers\PaymentController;
use App\Controllers\ProductController;
use App\Controllers\PurchaseController;
use App\Controllers\ReportController;
use App\Controllers\UserController;
use App\Core\Router;

$r = new Router();
$auth = fn (string ...$more) => ['auth', ...$more];

// Kalfa tanıtım sitesi (herkese açık)
$r->get('/', [LandingController::class, 'index']);
$r->post('/demo-talep', [LandingController::class, 'store'], ['throttle:5,1']);
$r->get('/demo-tesekkurler', [LandingController::class, 'thanks']);
$r->get('/robots.txt', [LandingController::class, 'robots']);
$r->get('/sitemap.xml', [LandingController::class, 'sitemap']);
$r->get('/up', [LandingController::class, 'health']);

// Giriş
$r->get('/login', [AuthController::class, 'showLogin'], ['guest']);
$r->post('/login', [AuthController::class, 'login'], ['guest', 'throttle:5,1']);     // brute-force koruması
$r->get('/parolami-unuttum', [PasswordResetController::class, 'requestForm'], ['guest']);
$r->post('/parolami-unuttum', [PasswordResetController::class, 'sendLink'], ['guest', 'throttle:3,1']);
$r->get('/parola-sifirla', [PasswordResetController::class, 'resetForm'], ['guest']);
$r->post('/parola-sifirla', [PasswordResetController::class, 'reset'], ['guest', 'throttle:5,1']);
$r->post('/logout', [AuthController::class, 'logout'], $auth());
$r->get('/baslangic', [AuthController::class, 'home'], $auth());

$r->get('/demo-talepleri', [LandingController::class, 'requests'], $auth('can:dashboard.view'));
$r->get('/panel', [DashboardController::class, 'index'], $auth('can:dashboard.view'));

// Cariler
$r->get('/cariler', [AccountController::class, 'index'], $auth('can:accounts.view'));
$r->get('/cariler/yeni', [AccountController::class, 'create'], $auth('can:accounts.manage'));
$r->post('/cariler', [AccountController::class, 'store'], $auth('can:accounts.manage'));
$r->get('/cariler/{id}', [AccountController::class, 'show'], $auth('can:accounts.view'));
$r->get('/cariler/{id}/duzenle', [AccountController::class, 'edit'], $auth('can:accounts.manage'));
$r->post('/cariler/{id}', [AccountController::class, 'update'], $auth('can:accounts.manage'));
$r->get('/cariler/{id}/ekstre.pdf', [AccountController::class, 'statementPdf'], $auth('can:statements.view'));
$r->post('/cariler/{id}/ekstre-gonder', [AccountController::class, 'sendStatement'], $auth('can:statements.view', 'throttle:10,1'));
$r->get('/raporlar/yaslandirma', [ReportController::class, 'aging'], $auth('can:reports.aging'));

// Ürün ve stok
$r->get('/urunler', [ProductController::class, 'index'], $auth('can:products.view'));
$r->get('/urunler/yeni', [ProductController::class, 'create'], $auth('can:products.manage'));
$r->post('/urunler', [ProductController::class, 'store'], $auth('can:products.manage'));
$r->get('/urunler/{id}/duzenle', [ProductController::class, 'edit'], $auth('can:products.manage'));
$r->post('/urunler/{id}', [ProductController::class, 'update'], $auth('can:products.manage'));
$r->post('/urunler/{id}/mal-kabul', [ProductController::class, 'receive'], $auth('can:stock.move'));
$r->get('/urunler/{id}', [ProductController::class, 'show'], $auth('can:stock.view'));
$r->get('/stok/kritik', [ProductController::class, 'critical'], $auth('can:stock.view'));
$r->post('/urunler/{id}/transfer', [ProductController::class, 'transfer'], $auth('can:stock.move'));
$r->post('/urunler/{id}/sayim', [ProductController::class, 'count'], $auth('can:stock.move'));

// Siparişler
$r->get('/siparisler', [OrderController::class, 'index'], $auth('can:orders.view'));
$r->get('/siparisler/yeni', [OrderController::class, 'create'], $auth('can:orders.create'));
$r->post('/siparisler', [OrderController::class, 'store'], $auth('can:orders.create'));
$r->get('/siparisler/{id}', [OrderController::class, 'show'], $auth('can:orders.view'));
$r->get('/onaylar', [OrderController::class, 'approvals'], $auth('can:orders.approve'));
$r->post('/siparisler/{id}/onay', [OrderController::class, 'approve'], $auth('can:orders.approve'));
$r->post('/siparisler/{id}/iptal', [OrderController::class, 'cancel'], $auth('can:orders.cancel'));
$r->post('/siparisler/{id}/sevk', [OrderController::class, 'dispatch'], $auth('can:dispatches.create'));
$r->post('/siparisler/{id}/fatura', [OrderController::class, 'invoice'], $auth('can:invoices.create'));

// Faturalar
$r->get('/faturalar', [InvoiceController::class, 'index'], $auth('can:invoices.view'));
$r->get('/faturalar/{id}', [InvoiceController::class, 'show'], $auth('can:invoices.view'));
$r->get('/faturalar/{id}/iade', [InvoiceController::class, 'returnForm'], $auth('can:invoices.create'));
$r->post('/faturalar/{id}/iade', [InvoiceController::class, 'storeReturn'], $auth('can:invoices.create'));
$r->get('/faturalar/{id}/gider-pusulasi.pdf', [InvoiceController::class, 'expenseSlip'], $auth('can:invoices.view'));
$r->get('/faturalar/{id}/ubl.xml', [InvoiceController::class, 'ubl'], $auth('can:invoices.view'));

// TL alış faturası ve tedarikçiye ödeme
$r->get('/alis-faturalari', [PurchaseController::class, 'index'], $auth('can:purchases.manage'));
$r->get('/alis-faturalari/yeni', [PurchaseController::class, 'create'], $auth('can:purchases.manage'));
$r->post('/alis-faturalari', [PurchaseController::class, 'store'], $auth('can:purchases.manage'));
$r->post('/cariler/{id}/odeme', [PurchaseController::class, 'pay'], $auth('can:purchases.manage'));
$r->get('/faturalar/{id}/tedarikci-iade', [PurchaseController::class, 'returnForm'], $auth('can:purchases.manage'));
$r->post('/faturalar/{id}/tedarikci-iade', [PurchaseController::class, 'storeReturn'], $auth('can:purchases.manage'));

// Dövizli tedarikçi (EUR) + TCMB kurları
$r->post('/cariler/{id}/doviz-fatura', [FxController::class, 'purchase'], $auth('can:payments.manage'));
$r->post('/cariler/{id}/doviz-odeme', [FxController::class, 'payment'], $auth('can:payments.manage'));
$r->match(['GET', 'POST'], '/kurlar', [FxController::class, 'rates'], $auth('can:rates.view'));
$r->post('/kurlar/manuel', [FxController::class, 'manualRate'], $auth('can:rates.view'));

// Tahsilat ve çekler
$r->get('/tahsilat/yeni', [PaymentController::class, 'create'], $auth('can:payments.manage'));
$r->post('/tahsilat', [PaymentController::class, 'store'], $auth('can:payments.manage'));
$r->get('/cekler', [PaymentController::class, 'cheques'], $auth('can:payments.manage'));
$r->post('/cekler/{id}', [PaymentController::class, 'settle'], $auth('can:payments.manage'));

// Eski veri aktarımı
$r->get('/aktarim-raporu', [ImportController::class, 'index'], $auth('can:import.run'));
$r->get('/aktarim-raporu.xlsx', [ImportController::class, 'download'], $auth('can:import.run'));

// Yapay zekâ asistanı (yalnızca patron, dakikada en fazla 10 soru)
$r->get('/asistan', [AssistantController::class, 'index'], $auth('can:assistant.use'));
$r->post('/asistan', [AssistantController::class, 'ask'], $auth('can:assistant.use', 'throttle:10,1'));
$r->post('/asistan/temizle', [AssistantController::class, 'clear'], $auth('can:assistant.use'));

$r->get('/kullanicilar', [UserController::class, 'index'], $auth('can:users.manage'));
$r->get('/kullanicilar/yeni', [UserController::class, 'create'], $auth('can:users.manage'));
$r->post('/kullanicilar', [UserController::class, 'store'], $auth('can:users.manage'));
$r->get('/kullanicilar/{id}/duzenle', [UserController::class, 'edit'], $auth('can:users.manage'));
$r->post('/kullanicilar/{id}', [UserController::class, 'update'], $auth('can:users.manage'));
$r->get('/parola', [UserController::class, 'passwordForm'], $auth());
$r->post('/parola', [UserController::class, 'changePassword'], $auth('throttle:5,1'));

$r->get('/yedek', [UserController::class, 'backupPage'], $auth('can:backup.download'));
$r->post('/yedek', [UserController::class, 'backup'], $auth('can:backup.download', 'throttle:3,10'));
$r->get('/islem-kaydi', [AuditController::class, 'index'], $auth('can:audit.view'));

// Saha satış mobil uygulaması API'si (Bearer token). Web ile aynı yetki haritası.
$r->post('/api/mobile/login', [MobileController::class, 'login'], ['throttle:5,1']);
$mobile = ['api', 'can:orders.create', 'throttle:60,1'];
$r->post('/api/mobile/logout', [MobileController::class, 'logout'], $mobile);
$r->get('/api/mobile/sync', [MobileController::class, 'sync'], $mobile);
$r->get('/api/mobile/orders', [MobileController::class, 'orders'], $mobile);
$r->post('/api/mobile/orders', [MobileController::class, 'storeOrder'], $mobile);
$r->post('/api/mobile/payments', [MobileController::class, 'storePayment'], ['api', 'can:payments.field', 'throttle:60,1']);

return $r;
