<?php

namespace App\Http\Middleware;

use App\Mcp\McpClients;
use App\Services\McpApps;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateMcpRedirectUris
{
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

        app(McpApps::class)->pruneUnusedClients();

        return $next($request);
    }
}
