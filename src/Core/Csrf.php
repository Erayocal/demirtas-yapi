<?php

namespace App\Core;

/** Form isteklerinde CSRF koruması: oturuma bağlı rastgele token, sabit zamanlı karşılaştırma. */
final class Csrf
{
    public static function token(): string
    {
        $t = Session::get('_csrf');
        if (!$t) {
            $t = bin2hex(random_bytes(32));
            Session::put('_csrf', $t);
        }
        return $t;
    }

    public static function check(Request $r): void
    {
        $sent = (string) ($r->body['_token'] ?? $r->header('X-CSRF-TOKEN') ?? '');
        if ($sent === '' || !hash_equals(self::token(), $sent)) throw new HttpException(419);
    }
}
