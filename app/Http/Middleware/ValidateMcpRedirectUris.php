<?php

namespace App\Http\Middleware;

use App\Mcp\McpClients;
use App\Services\McpApps;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ValidateMcpRedirectUris
{
    // Counts only successful registrations, so invalid requests cannot use up the ceiling.
    private const REGISTERED = 'mcp-oauth-registered';

    private const DAILY_REGISTRATIONS = 1000;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs('mcp.oauth.register')) {
            return $next($request);
        }
        $uris = $request->input('redirect_uris');
        if (! is_array($uris)) {
            return $next($request);
        }
        $origins = array_values(array_filter((array) config('mcp.extra_redirect_origins', []), is_string(...)));
        $schemes = array_values(array_filter((array) config('mcp.extra_custom_schemes', []), is_string(...)));
        foreach ($uris as $index => $uri) {
            if (is_string($uri) && ! McpClients::allows($uri, $origins, $schemes)) {
                return response()->json([
                    'error' => 'invalid_redirect_uri',
                    'error_description' => "redirect_uris.$index is not a return address this WebMail accepts.",
                ], 400);
            }
        }

        if (RateLimiter::tooManyAttempts(self::REGISTERED, self::DAILY_REGISTRATIONS)) {
            return response()->json(['error' => 'temporarily_unavailable', 'error_description' => 'Too many apps registered today. Try again tomorrow.'], 429);
        }
        app(McpApps::class)->pruneUnusedClients();
        $response = $next($request);
        if ($response->getStatusCode() === 201) {
            RateLimiter::hit(self::REGISTERED, 86400);
        }

        return $response;
    }
}
