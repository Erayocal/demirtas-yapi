<?php

namespace App\Core;

final class Response
{
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = ['Content-Type' => 'text/html; charset=utf-8'],
    ) {}

    public static function html(string $body, int $status = 200): self { return new self($body, $status); }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self('', $status, ['Location' => $to]);
    }

    /** Bir önceki sayfaya dön (yalnızca aynı sitedeki adrese) */
    public static function back(string $fallback = '/baslangic'): self
    {
        $ref = Request::current()?->server['HTTP_REFERER'] ?? '';
        $path = parse_url($ref, PHP_URL_PATH);
        $q = parse_url($ref, PHP_URL_QUERY);
        return self::redirect($path ? $path . ($q ? "?$q" : '') : $fallback);
    }

    public static function download(string $body, string $filename, string $type): self
    {
        return new self($body, 200, ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="' . $filename . '"']);
    }

    public function with(string $key, mixed $value): self
    {
        Session::flash($key, $value);
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        $headers = $this->headers + [
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
        if (Config::isProduction()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
            // Tanıtım sitesindeki GA4 ve Meta Pixel için yalnızca gerekli alan adlarına izin verilir
            $headers['Content-Security-Policy'] = implode('; ', [
                "default-src 'self'",
                "script-src 'self' https://www.googletagmanager.com https://connect.facebook.net",
                "connect-src 'self' https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com https://www.facebook.com https://connect.facebook.net",
                "img-src 'self' data: https://*.google-analytics.com https://www.googletagmanager.com https://www.facebook.com",
                "style-src 'self' 'unsafe-inline'",
                "frame-src https://www.facebook.com",
                "frame-ancestors 'none'",
            ]);
        }
        foreach ($headers as $k => $v) header("$k: $v");
        echo $this->body;
    }
}
