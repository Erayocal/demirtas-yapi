<?php

namespace App\Core;

use App\Services\SalesException;

/**
 * İstek -> yanıt. Hatalar burada kullanıcıya uygun yanıta çevrilir:
 *  - doğrulama hatası: forma geri dön (alan mesajlarıyla) / JSON 422
 *  - iş kuralı ihlali (SalesException): Türkçe mesajla geri dön / JSON 422
 *  - 403/404/419/429: Türkçe hata sayfası / JSON
 *  - beklenmeyen hata: kayda yazılır, kullanıcıya ayrıntı gösterilmez (APP_DEBUG kapalıyken)
 */
final class Kernel
{
    private static ?Router $router = null;

    public static function router(): Router
    {
        return self::$router ??= require dirname(__DIR__) . '/routes.php';
    }

    public static function handle(Request $request): Response
    {
        Request::setCurrent($request);
        $old = fn () => array_diff_key($request->body, ['password' => 1, '_token' => 1]);
        try {
            return self::router()->dispatch($request);
        } catch (ValidationException $e) {
            return $request->wantsJson()
                ? Response::json(['message' => $e->getMessage(), 'errors' => $e->errors], 422)
                : Response::back()->with('_errors', $e->errors)->with('_old', $old());
        } catch (\App\Services\SalesException $e) {
            return $request->wantsJson()
                ? Response::json(['message' => $e->getMessage()], 422)
                : Response::back()->with('error', $e->getMessage())->with('_old', $old());
        } catch (HttpException $e) {
            return $request->wantsJson()
                ? Response::json(['message' => $e->getMessage()], $e->status)
                : Response::html(View::render('errors/http', ['status' => $e->status, 'heading' => match ($e->status) {
                    403 => 'Bu sayfaya erişim yetkiniz yok', 404 => 'Sayfa bulunamadı', 419 => 'Oturum süresi doldu',
                    429 => 'Çok fazla deneme', 405 => 'Bu işlem desteklenmiyor', default => 'Hata' }, 'message' => match ($e->status) {
                    403 => 'Rolünüz bu ekranı görmeye izin vermiyor. Yetki gerekiyorsa patronla görüşün.',
                    404 => 'Aradığınız kayıt silinmiş veya adres hatalı olabilir.',
                    419 => 'Güvenlik nedeniyle form süresi doldu. Sayfayı yenileyip tekrar deneyin.',
                    default => $e->getMessage() }], null), $e->status);
        } catch (\Throwable $e) {
            error_log((string) $e);
            if (Config::get('APP_ENV') === 'testing') throw $e;
            $msg = Config::get('APP_DEBUG') ? $e->getMessage() : 'Beklenmeyen bir hata oluştu. Kayıt alındı; lütfen tekrar deneyin.';
            return $request->wantsJson()
                ? Response::json(['message' => $msg], 500)
                : Response::html(View::render('errors/http', ['status' => 500, 'heading' => 'Sunucu hatası', 'message' => $msg], null), 500);
        }
    }
}
