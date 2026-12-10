<?php

namespace App\Http\Middleware;

use App\Services\McpApps;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class HardenPassportRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('passport.authorizations.authorize')) {
            // Passport logs the person out for prompt=login, so any site could sign them out with a link.
            if ($request->query->has('prompt')) {
                $prompt = array_values(array_filter(preg_split('/\s+/', (string) $request->query('prompt')) ?: [], fn (string $value): bool => $value !== '' && $value !== 'login'));
                $prompt === [] ? $request->query->remove('prompt') : $request->query->set('prompt', implode(' ', $prompt));
            }
            // Registered clients are public, so a plain challenge would put the verifier itself in the URL.
            if ($request->query->has('code_challenge') && $request->query('code_challenge_method') !== 'S256') {
                return response('Use PKCE with code_challenge_method=S256.', 400)->header('Content-Type', 'text/plain; charset=utf-8');
            }
        }
        if ($request->routeIs('passport.token')) {
            return DB::transaction(function () use ($request, $next): Response {
                app(McpApps::class)->lockTokens();

                return $next($request);
            });
        }

        return $next($request);
    }
}
