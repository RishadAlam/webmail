<?php

namespace App\Providers;

use App\Http\Responses\McpConsentResponse;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::$deviceCodeGrantEnabled = false;
        if (! config('webmail.mcp_enabled')) {
            Passport::ignoreRoutes();
        }
    }

    public function boot(): void
    {
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(30));
        Passport::authorizationView(fn (array $parameters) => app(McpConsentResponse::class)($parameters));

        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(120)->by('mcp:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('mcp-oauth', fn (Request $request) => $request->isMethod('POST')
            ? [Limit::perMinute(10)->by('mcp-oauth-post:'.$request->ip()), Limit::perDay(50)->by('mcp-oauth-post-day:'.$request->ip())]
            : Limit::perMinute(60)->by('mcp-oauth:'.$request->ip()));
    }
}
