<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Tarayıcı tarafı ek korumalar: clickjacking, MIME sniffing, XSS için CSP. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        if (app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            // Tanıtım sitesindeki GA4 ve Meta Pixel için yalnızca gerekli alan adlarına izin verilir
            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self' https://www.googletagmanager.com https://connect.facebook.net",
                "connect-src 'self' https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com https://www.facebook.com https://connect.facebook.net",
                "img-src 'self' data: https://*.google-analytics.com https://www.googletagmanager.com https://www.facebook.com",
                "style-src 'self' 'unsafe-inline'",
                "frame-src https://www.facebook.com",
                "frame-ancestors 'none'",
            ]));
        }
        return $response;
    }
}
