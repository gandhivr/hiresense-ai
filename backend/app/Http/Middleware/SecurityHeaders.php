<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers on every response from Laravel (API answers and resume PDFs).
 * The React app's own pages are served by Vite in development and by nginx in Docker,
 * which sets its own Content-Security-Policy (infrastructure/frontend/security-headers.conf).
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        // Same-origin only: the SPA's own requests keep their Referer, which Sanctum needs.
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        // JSON is never a page, so it may load and run nothing. PDFs get no CSP: some
        // browsers' built-in PDF viewers stop working under a strict policy.
        if (str_contains((string) $headers->get('Content-Type'), 'json')) {
            $headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        $headers->remove('X-Powered-By');
        if (! app()->runningInConsole()) {
            header_remove('X-Powered-By'); // added by PHP itself when expose_php is on
        }

        return $response;
    }
}
