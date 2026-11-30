<?php

/**
 * Tek giriş noktası (front controller). Tüm istekler buraya gelir:
 * oturum → yönlendirici (src/routes.php) → denetleyici → yanıt. Hata yönetimi: src/Core/Kernel.php
 */

use App\Core\Kernel;
use App\Core\Request;
use App\Core\Session;

// Yerel geliştirme sunucusu (php -S): gerçek dosyaları (CSS/JS/görsel) doğrudan ver
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) return false;

require dirname(__DIR__) . '/src/bootstrap.php';

$request = Request::capture();
if (!$request->isApi()) Session::start($request->isSecure());
Kernel::handle($request)->send();
