<?php

namespace App\Http\Responses;

use App\Http\Middleware\PrivateResponse;
use App\Mcp\McpClients;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Vite;
use Inertia\Inertia;
use Laravel\Passport\Client;
use Symfony\Component\HttpFoundation\Response;

class McpConsentResponse
{
    /** @param array<string, mixed> $parameters */
    public function __invoke(array $parameters): Response
    {
        ['request' => $request, 'client' => $client, 'user' => $user, 'authToken' => $authToken] = $parameters;
        if (! $request instanceof Request || ! $client instanceof Client || ! $user instanceof User || ! is_string($authToken)) {
            throw new \LogicException('Passport passed unexpected authorization view parameters.');
        }
        // The page needs its own CSP, which only a full page load applies.
        if ($request->header('X-Inertia')) {
            return Inertia::location($request->fullUrl());
        }
        // A new approval starts with sending off, even if an earlier connection of this app had it on.
        DB::table('mcp_app_permissions')->where('user_id', $user->id)->where('client_id', $client->getKey())->update(['can_send' => false, 'updated_at' => now()]);
        $redirect = (string) $request->query('redirect_uri', $client->redirect_uris[0] ?? '');
        $response = Inertia::render('oauth/authorize', [
            'client' => ['id' => (string) $client->getKey(), 'name' => $client->name, 'destination' => McpClients::destination($redirect)],
            'account' => ['name' => $user->name, 'email' => $user->email],
            'authorization' => [
                'auth_token' => $authToken,
                'state' => (string) $request->query('state', ''),
                'client_id' => (string) $client->getKey(),
                'csrf_token' => csrf_token(),
                'url' => route('passport.authorizations.approve'),
            ],
        ])->toResponse($request);
        $response->headers->set('Content-Security-Policy', PrivateResponse::policy((string) Vite::cspNonce(), self::origin($redirect)));

        return $response;
    }

    private static function origin(string $uri): ?string
    {
        $parts = parse_url($uri);
        if (! is_array($parts) || empty($parts['scheme'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (in_array($scheme, config('mcp.custom_schemes', []), true)) {
            return $scheme.':';
        }
        if (! in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
