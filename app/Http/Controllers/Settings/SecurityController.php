<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\TrustedDevice;
use App\Services\MailDomains;
use App\Services\McpApps;
use App\Services\SignedInAccounts;
use App\Services\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $props = [
            /* @chisel-2fa */
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            /* @end-chisel-2fa */
            /* @chisel-passkeys */
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            /* @end-chisel-passkeys */
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'recoveryEmail' => $request->user()->recovery_email_verified_at ? $request->user()->recovery_email : null,
            'webmailDomains' => app(MailDomains::class)->all(),
            'trustedDevices' => $request->user()->trustedDevices()->where('expires_at', '>', now())->latest('last_used_at')->get()
                ->map(fn (TrustedDevice $device) => [
                    'id' => $device->id, 'label' => $device->label, 'current' => app(TrustedDevices::class)->isCurrent($request, $device),
                    'last_used_at' => $device->last_used_at?->toIso8601String(), 'expires_at' => $device->expires_at->toIso8601String(),
                ])->values()->all(),
        ];

        /* @chisel-2fa */
        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }
        /* @end-chisel-2fa */

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request) {
            $request->user()->forceFill([
                'password' => $request->validated('password'),
                'remember_token' => Str::random(60),
                'auth_version' => $request->user()->auth_version + 1,
            ])->save();

            DB::connection(config('session.connection'))
                ->table(config('session.table'))
                ->where('user_id', $request->user()->getAuthIdentifier())
                ->where('id', '!=', $request->session()->getId())
                ->delete();
            app(TrustedDevices::class)->forgetOthers($request, $request->user());
            app(McpApps::class)->revokeAll($request->user()->id);
        });
        app(SignedInAccounts::class)->remember($request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Password updated. Other sessions have been signed out.')]);

        return back();
    }
}
