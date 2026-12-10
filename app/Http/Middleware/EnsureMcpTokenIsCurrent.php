<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\McpApps;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureMcpTokenIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->token() : null;
        if (! $user instanceof User || ! $token instanceof AccessToken || ! app(McpApps::class)->tokenIsCurrent($user->id, (string) $token->oauth_access_token_id, (string) $token->oauth_client_id)) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return $next($request);
    }
}
