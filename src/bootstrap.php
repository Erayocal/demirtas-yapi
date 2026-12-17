<?php

use App\Core\Config;
use App\Core\View;

require_once dirname(__DIR__) . '/vendor/autoload.php';

Config::load(dirname(__DIR__));
date_default_timezone_set((string) Config::get('APP_TIMEZONE', 'Europe/Istanbul'));
mb_internal_encoding('UTF-8');
View::$dir = dirname(__DIR__) . '/templates';

// Şablonlarda kısa adlar
foreach (['Fmt' => App\Support\Fmt::class, 'Permissions' => App\Support\Permissions::class] as $alias => $class) {
    if (!class_exists($alias, false)) class_alias($class, $alias);
}

// Kendi kodumuzdaki uyarı/bildirimler (ör. tanımsız değişken) sessizce null ile devam edip yanlış kayıt yazmasın:
// hataya çevrilir, işlem transaction ile geri alınır. Üçüncü taraf kütüphanelerin (PDF, Excel) uyarılarına dokunulmaz.
set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    if (!($no & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE)) || !str_starts_with($file, __DIR__)) return false;
    throw new \ErrorException($msg, 0, $no, $file, $line);
});

