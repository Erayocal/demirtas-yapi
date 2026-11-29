<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FxController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

/*
| Her route sunucu tarafında "can:<yetki>" ile korunur (yetki haritası: app/Support/Permissions.php).
| Yetkisiz kullanıcı menüde görmez; URL'yi elle yazarsa 403 alır.
*/

// Kalfa tanıtım sitesi (herkese açık)
Route::get('/', [LandingController::class, 'index'])->name('landing');
Route::post('/demo-talep', [LandingController::class, 'store'])->name('landing.demo')->middleware('throttle:5,1');
Route::get('/demo-tesekkurler', [LandingController::class, 'thanks'])->name('landing.thanks');
Route::get('/robots.txt', [LandingController::class, 'robots']);
Route::get('/sitemap.xml', [LandingController::class, 'sitemap']);

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');   // brute-force koruması
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/baslangic', [AuthController::class, 'home'])->name('home');
    Route::get('/demo-talepleri', [LandingController::class, 'requests'])->name('landing.requests')->middleware('can:dashboard.view');
    Route::get('/panel', [DashboardController::class, 'index'])->name('dashboard')->middleware('can:dashboard.view');

    // Cariler
    Route::middleware('can:accounts.view')->group(function () {
        Route::get('/cariler', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('/cariler/{account}', [AccountController::class, 'show'])->name('accounts.show')->whereNumber('account');
    });
    Route::middleware('can:accounts.manage')->group(function () {
        Route::get('/cariler/yeni', [AccountController::class, 'create'])->name('accounts.create');
        Route::post('/cariler', [AccountController::class, 'store'])->name('accounts.store');
        Route::get('/cariler/{account}/duzenle', [AccountController::class, 'edit'])->name('accounts.edit');
        Route::put('/cariler/{account}', [AccountController::class, 'update'])->name('accounts.update');
    });
    Route::get('/cariler/{account}/ekstre.pdf', [AccountController::class, 'statementPdf'])->name('accounts.statement')->middleware('can:statements.view');
    Route::get('/raporlar/yaslandirma', [ReportController::class, 'aging'])->name('reports.aging')->middleware('can:reports.aging');

    // Ürün ve stok
    Route::get('/urunler', [ProductController::class, 'index'])->name('products.index')->middleware('can:products.view');
    Route::get('/urunler/{product}', [ProductController::class, 'show'])->name('products.show')->middleware('can:stock.view');
    Route::get('/stok/kritik', [ProductController::class, 'critical'])->name('stock.critical')->middleware('can:stock.view');
    Route::middleware('can:stock.move')->group(function () {
        Route::post('/urunler/{product}/transfer', [ProductController::class, 'transfer'])->name('products.transfer');
        Route::post('/urunler/{product}/sayim', [ProductController::class, 'count'])->name('products.count');
    });

    // Siparişler
    Route::middleware('can:orders.view')->group(function () {
        Route::get('/siparisler', [OrderController::class, 'index'])->name('orders.index');
        Route::get('/siparisler/{order}', [OrderController::class, 'show'])->name('orders.show')->whereNumber('order');
    });
    Route::middleware('can:orders.create')->group(function () {
        Route::get('/siparisler/yeni', [OrderController::class, 'create'])->name('orders.create');
        Route::post('/siparisler', [OrderController::class, 'store'])->name('orders.store');
    });
    Route::middleware('can:orders.approve')->group(function () {
        Route::get('/onaylar', [OrderController::class, 'approvals'])->name('orders.approvals');
        Route::post('/siparisler/{order}/onay', [OrderController::class, 'approve'])->name('orders.approve');
    });
    Route::post('/siparisler/{order}/sevk', [OrderController::class, 'dispatch'])->name('orders.dispatch')->middleware('can:dispatches.create');
    Route::post('/siparisler/{order}/fatura', [OrderController::class, 'invoice'])->name('orders.invoice')->middleware('can:invoices.create');

    // Faturalar
    Route::middleware('can:invoices.view')->group(function () {
        Route::get('/faturalar', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/faturalar/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/faturalar/{invoice}/ubl.xml', [InvoiceController::class, 'ubl'])->name('invoices.ubl');
    });

    // Dövizli tedarikçi (EUR) + TCMB kurları
    Route::middleware('can:payments.manage')->group(function () {
        Route::post('/cariler/{account}/doviz-fatura', [FxController::class, 'purchase'])->name('fx.purchase');
        Route::post('/cariler/{account}/doviz-odeme', [FxController::class, 'payment'])->name('fx.payment');
    });
    Route::match(['get', 'post'], '/kurlar', [FxController::class, 'rates'])->name('fx.rates')->middleware('can:rates.view');

    // Tahsilat ve çekler
    Route::middleware('can:payments.manage')->group(function () {
        Route::get('/tahsilat/yeni', [PaymentController::class, 'create'])->name('payments.create');
        Route::post('/tahsilat', [PaymentController::class, 'store'])->name('payments.store');
        Route::get('/cekler', [PaymentController::class, 'cheques'])->name('cheques.index');
        Route::post('/cekler/{payment}', [PaymentController::class, 'settle'])->name('cheques.settle');
    });

    Route::middleware('can:import.run')->group(function () {
        Route::get('/aktarim-raporu', [ImportController::class, 'index'])->name('import.index');
        Route::get('/aktarim-raporu.xlsx', [ImportController::class, 'download'])->name('import.download');
    });

    // Yapay zekâ asistanı (yalnızca patron, dakikada en fazla 10 soru)
    Route::middleware('can:assistant.use')->group(function () {
        Route::get('/asistan', [AssistantController::class, 'index'])->name('assistant.index');
        Route::post('/asistan', [AssistantController::class, 'ask'])->name('assistant.ask')->middleware('throttle:10,1');
        Route::post('/asistan/temizle', [AssistantController::class, 'clear'])->name('assistant.clear');
    });

    Route::get('/islem-kaydi', [AuditController::class, 'index'])->name('audit.index')->middleware('can:audit.view');
});
