<?php

namespace App\Providers;

/* @chisel-registration */

use App\Actions\Auth\RememberSignedInAccount;
/* @end-chisel-registration */
use App\Actions\Auth\SkipChallengeOnTrustedDevice;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\PrivateLoginResponse;
use App\Services\SignedInAccounts;
use App\Services\TrustedDevices;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponse::class, PrivateLoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponse::class, PrivateLoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen([
            ValidTwoFactorAuthenticationCodeProvided::class,
            TwoFactorAuthenticationConfirmed::class,
        ], function ($event) {
            request()->session()->put('webmail.mfa_user', $event->user->getAuthIdentifier());
            if ($event instanceof ValidTwoFactorAuthenticationCodeProvided) {
                if (request()->boolean('trust_device')) {
                    app(TrustedDevices::class)->trust(request(), $event->user);
                }
                app(SignedInAccounts::class)->remember($event->user, (bool) request()->session()->get('login.remember', false));
            }
        });
        Event::listen(Logout::class, fn () => app(SignedInAccounts::class)->forgetDevice());
        Event::listen(TwoFactorAuthenticationDisabled::class, fn ($event) => app(TrustedDevices::class)->forget($event->user));
        Fortify::authenticateThrough(fn () => array_filter([
            config('fortify.limiters.login') ? null : EnsureLoginIsNotThrottled::class,
            CanonicalizeUsername::class,
            SkipChallengeOnTrustedDevice::class,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
            RememberSignedInAccount::class,
        ]));
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        /* @chisel-registration */
        Fortify::createUsersUsing(CreateNewUser::class);
        /* @end-chisel-registration */
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => true,
            'status' => $request->session()->get('status'),
            'email' => (string) $request->query('email', ''),
        ]));

        /* @chisel-2fa */
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));
        /* @end-chisel-2fa */

        /* @chisel-password-confirmation */
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
        /* @end-chisel-password-confirmation */
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        /* @chisel-2fa */
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
        /* @end-chisel-2fa */

        RateLimiter::for('confirm-password', fn (Request $request) => Limit::perMinute(6)->by('confirm-password|'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('password-recovery', fn (Request $request) => [
            Limit::perMinutes(15, 3)->by('recover|'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perHour(10)->by('recover|'.$request->ip()),
        ]);

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        /* @chisel-passkeys */
        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
        /* @end-chisel-passkeys */
    }
}
