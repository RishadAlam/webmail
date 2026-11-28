<?php

namespace App\Actions\Auth;

use App\Services\TrustedDevices;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;

class SkipChallengeOnTrustedDevice extends RedirectIfTwoFactorAuthenticatable
{
    /**
     * @param  Request  $request
     * @param  callable  $next
     */
    public function handle($request, $next)
    {
        $user = $this->validateCredentials($request);
        if ($user?->two_factor_secret && $user->two_factor_confirmed_at !== null && app(TrustedDevices::class)->recognizes($request, $user)) {
            $request->session()->put('webmail.mfa_user', $user->id);

            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
