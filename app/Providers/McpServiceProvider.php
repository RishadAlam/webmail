<?php

namespace App\Providers;

use App\Http\Responses\McpConsentResponse;
use App\Services\McpApps;
use Carbon\CarbonInterval;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Events\AccessTokenCreated;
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
        Event::listen(AccessTokenCreated::class, fn (AccessTokenCreated $event) => app(McpApps::class)->recordTokenGeneration($event->tokenId));
        Passport::authorizationView(fn (array $parameters) => app(McpConsentResponse::class)($parameters));

        RateLimiter::for('mcp-ip', fn (Request $request) => Limit::perMinute(240)->by('mcp-ip:'.self::client($request)));
        RateLimiter::for('mcp', fn (Request $request) => Limit::perMinute(120)->by('mcp:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('mcp-oauth', fn (Request $request) => $request->isMethod('POST')
            ? [Limit::perMinute(10)->by('mcp-oauth-post:'.self::client($request)), Limit::perDay(50)->by('mcp-oauth-post-day:'.self::client($request))]
            : Limit::perMinute(60)->by('mcp-oauth:'.self::client($request)));
    }

    // One IPv6 host usually controls a whole /64, so it counts as one client.
    private static function client(Request $request): string
    {
        $ip = (string) $request->ip();
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($ip) : false;

        return $packed !== false ? bin2hex(substr($packed, 0, 8)).'::/64' : $ip;
    }
}
