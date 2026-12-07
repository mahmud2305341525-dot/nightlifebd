<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff', false);
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN', false);
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $response->headers->set('Permissions-Policy', 'camera=(), payment=(), usb=(), geolocation=(self), microphone=(self)', false);

        if ($request->isSecure() || app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        }

        if ((bool) config('nightlife.security.csp_enabled', true)) {
            $headerName = config('nightlife.security.csp_mode', 'enforce') === 'report-only'
                ? 'Content-Security-Policy-Report-Only'
                : 'Content-Security-Policy';

            if (! $response->headers->has($headerName)) {
                $response->headers->set($headerName, $this->buildCspPolicy());
            }
        }

        return $response;
    }

    private function buildCspPolicy(): string
    {
        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            "object-src 'none'",
            // Preserves Vite modules, Alpine expression evaluation, inline dark-mode bootstrap, Leaflet, MapLibre, Chart.js, Turnstile.
            "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://unpkg.com https://cdn.jsdelivr.net https://challenges.cloudflare.com",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net https://fonts.googleapis.com https://unpkg.com https://cdn.jsdelivr.net",
            "font-src 'self' data: https://fonts.bunny.net https://fonts.gstatic.com",
            "img-src 'self' data: blob: https://*.openstreetmap.org https://server.arcgisonline.com https://tiles.openfreemap.org https://unpkg.com https://cdn.jsdelivr.net",
            "connect-src 'self' https://tiles.openfreemap.org https://*.openstreetmap.org https://nominatim.openstreetmap.org https://server.arcgisonline.com https://challenges.cloudflare.com https://cdn.jsdelivr.net https://unpkg.com",
            "worker-src 'self' blob:",
            "frame-src 'self' https://challenges.cloudflare.com",
        ];

        return implode('; ', $directives);
    }
}
