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
