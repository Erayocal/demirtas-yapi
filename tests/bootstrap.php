<?php

require dirname(__DIR__) . '/vendor/autoload.php';
// .env yüklenmez: testler yalnızca phpunit.xml / ortam değişkenleriyle çalışır
App\Core\Config::load('/nonexistent');
date_default_timezone_set('Europe/Istanbul');
mb_internal_encoding('UTF-8');
App\Core\View::$dir = dirname(__DIR__) . '/templates';
foreach (['Fmt' => App\Support\Fmt::class, 'Permissions' => App\Support\Permissions::class] as $alias => $class) {
    if (!class_exists($alias, false)) class_alias($class, $alias);
}
