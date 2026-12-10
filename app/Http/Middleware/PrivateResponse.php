<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;

class PrivateResponse
{
    public function handle(Request $request, Closure $next): mixed
    {
        Vite::useCspNonce();
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Laravel's back() and validation redirects need a same-origin Referer; other sites still get none.
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', self::policy((string) Vite::cspNonce()));
        }

        return $response;
    }

    // Chrome applies form-action to redirects after a submit, so a form that ends on another site must name it.
    public static function policy(string $nonce, ?string $formTarget = null): string
    {
        $formAction = trim("'self' ".($formTarget ?? ''));

        return "default-src 'self'; script-src 'self' 'nonce-$nonce'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action $formAction; frame-ancestors 'none'";
    }
}
