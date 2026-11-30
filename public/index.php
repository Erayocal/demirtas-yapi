<?php

/**
 * Tek giriş noktası (front controller). Tüm istekler buraya gelir:
 * oturum → yönlendirici (routes.php) → denetleyici → yanıt. Hatalar burada Türkçe sayfaya/JSON'a çevrilir.
 */

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\View;
use App\Services\SalesException;

// Yerel geliştirme sunucusu (php -S): gerçek dosyaları (CSS/JS/görsel) doğrudan ver
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) return false;

require dirname(__DIR__) . '/src/bootstrap.php';

$request = Request::capture();
if (!$request->isApi()) Session::start($request->isSecure());

try {
    $response = (require dirname(__DIR__) . '/src/routes.php')->dispatch($request);
} catch (ValidationException $e) {
    $response = $request->wantsJson()
        ? Response::json(['message' => $e->getMessage(), 'errors' => $e->errors], 422)
        : Response::back()->with('_errors', $e->errors)->with('_old', array_diff_key($request->body, ['password' => 1, '_token' => 1]));
} catch (SalesException $e) {
    // İş kuralı ihlalleri kullanıcıya Türkçe mesajla geri döner (500 hatası değil)
    $response = $request->wantsJson()
        ? Response::json(['message' => $e->getMessage()], 422)
        : Response::back()->with('error', $e->getMessage())->with('_old', array_diff_key($request->body, ['password' => 1, '_token' => 1]));
} catch (HttpException $e) {
    $response = $request->wantsJson()
        ? Response::json(['message' => $e->getMessage()], $e->status)
        : Response::html(View::render('errors/http', ['status' => $e->status, 'heading' => match ($e->status) {
            403 => 'Bu sayfaya erişim yetkiniz yok', 404 => 'Sayfa bulunamadı', 419 => 'Oturum süresi doldu',
            429 => 'Çok fazla deneme', 405 => 'Bu işlem desteklenmiyor', default => 'Hata' }, 'message' => match ($e->status) {
            403 => 'Rolünüz bu ekranı görmeye izin vermiyor. Yetki gerekiyorsa patronla görüşün.',
            404 => 'Aradığınız kayıt silinmiş veya adres hatalı olabilir.',
            419 => 'Güvenlik nedeniyle form süresi doldu. Sayfayı yenileyip tekrar deneyin.',
            default => $e->getMessage() }], null), $e->status);
} catch (Throwable $e) {
    error_log((string) $e);
    $msg = Config::get('APP_DEBUG') ? $e->getMessage() : 'Beklenmeyen bir hata oluştu. Kayıt alındı; lütfen tekrar deneyin.';
    $response = $request->wantsJson()
        ? Response::json(['message' => $msg], 500)
        : Response::html(View::render('errors/http', ['status' => 500, 'heading' => 'Sunucu hatası', 'message' => $msg], null), 500);
}

$response->send();
