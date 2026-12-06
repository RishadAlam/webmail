<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\SignedInAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class AccountSwitchController extends Controller
{
    public function switch(Request $request, int $account, SignedInAccounts $accounts): RedirectResponse
    {
        $user = $accounts->usable($account);
        if (! $user) {
            return redirect('/login')->with('status', 'Sign in again to use that account.');
        }
        if ($request->user()?->id !== $user->id) {
            if ($accounts->verifiedSecondFactor($user->id)) {
                $request->session()->put('webmail.mfa_user', $user->id);
            } else {
                $request->session()->forget('webmail.mfa_user');
            }
            $guard = Auth::guard('web');
            $stay = $accounts->staysSignedIn($user);
            $guard->login($user, $stay);
            if (! $stay) {
                Cookie::queue(Cookie::forget($guard->getRecallerName()));
            }
            $request->session()->forget(['auth.password_confirmed_at', 'url.intended']);
            $request->session()->regenerate();
            $request->session()->put('password_hash_web', $user->getAuthPassword());
        }

        return redirect('/mail');
    }

    public function add(Request $request): RedirectResponse
    {
        if ($request->user()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->forget(['webmail.mfa_user', 'password_hash_web', 'url.intended', 'auth.password_confirmed_at']);
            $request->session()->regenerateToken();
        }

        return redirect('/login');
    }

    public function forget(Request $request, int $account, SignedInAccounts $accounts): RedirectResponse
    {
        $accounts->forget($account);
        if ($request->user()?->id === $account) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->forget(['webmail.mfa_user', 'password_hash_web', 'auth.password_confirmed_at']);
            $request->session()->regenerateToken();
        }

        return redirect('/login');
    }
}
