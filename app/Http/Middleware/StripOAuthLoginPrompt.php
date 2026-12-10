<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Passport logs the person out for prompt=login, so any site could sign them out with a link; WebMail asks for sign-in on its own terms.
class StripOAuthLoginPrompt
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('passport.authorizations.authorize') && $request->query->has('prompt')) {
            $prompt = array_values(array_filter(preg_split('/\s+/', (string) $request->query('prompt')) ?: [], fn (string $value): bool => $value !== '' && $value !== 'login'));
            $prompt === [] ? $request->query->remove('prompt') : $request->query->set('prompt', implode(' ', $prompt));
        }

        return $next($request);
    }
}
