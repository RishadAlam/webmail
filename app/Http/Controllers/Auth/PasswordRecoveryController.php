<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountCodes;
use App\Services\McpApps;
use App\Services\SignedInAccounts;
use App\Services\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Forgotten-password recovery through a one-time code sent to the account's verified recovery email. */
class PasswordRecoveryController extends Controller
{
    private const EMAIL = 'webmail.reset_email';

    private const VERIFIED = 'webmail.reset_user';

    public function request(Request $request): Response
    {
        return Inertia::render('auth/forgot-password', ['email' => (string) $request->query('email', '')]);
    }

    public function send(Request $request, AccountCodes $codes): RedirectResponse
    {
        $email = mb_strtolower(trim((string) $request->validate(['email' => 'required|email:rfc|max:254'])['email']));
        $user = User::where('email', $email)->where('active', true)->first();
        if ($user?->recovery_email && $user->recovery_email_verified_at) {
            $codes->issue($user, 'reset', $user->recovery_email);
        }
        $request->session()->put(self::EMAIL, $email);
        $request->session()->forget(self::VERIFIED);

        return redirect('/forgot-password/code');
    }

    public function code(Request $request): Response|RedirectResponse
    {
        $email = $request->session()->get(self::EMAIL);
        if (! is_string($email)) {
            return redirect('/forgot-password');
        }

        return Inertia::render('auth/forgot-password-code', ['email' => $email, 'minutes' => AccountCodes::MINUTES]);
    }

    public function verify(Request $request, AccountCodes $codes): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/']])['code'];
        $email = $request->session()->get(self::EMAIL);
        $user = is_string($email) ? User::where('email', $email)->where('active', true)->first() : null;
        if (! $user || $codes->consume($user, 'reset', trim($code)) === false) {
            throw ValidationException::withMessages(['code' => 'Wrong code. Try again or request a new one.']);
        }
        $request->session()->regenerate();
        $request->session()->put(self::VERIFIED, ['id' => $user->id, 'until' => now()->addMinutes(AccountCodes::MINUTES)->timestamp]);

        return redirect('/reset-password');
    }

    public function edit(Request $request): Response|RedirectResponse
    {
        $user = $this->verifiedUser($request);
        if (! $user) {
            return redirect('/forgot-password');
        }

        return Inertia::render('auth/reset-password', ['email' => $user->email, 'passwordRules' => Password::defaults()->toPasswordRulesString()]);
    }

    public function update(Request $request, TrustedDevices $devices, SignedInAccounts $accounts): RedirectResponse
    {
        $user = $this->verifiedUser($request);
        if (! $user) {
            return redirect('/forgot-password');
        }
        $password = $request->validate(['password' => ['required', 'string', Password::default(), 'confirmed']])['password'];
        DB::transaction(function () use ($user, $password, $devices) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60), 'auth_version' => $user->auth_version + 1])->save();
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
            $devices->forget($user);
            app(McpApps::class)->revokeAll($user->id);
            DB::table('audit_events')->insert(['user_id' => $user->id, 'action' => 'user.password_recovered', 'target' => (string) $user->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $accounts->forget($user->id);
        $request->session()->forget([self::EMAIL, self::VERIFIED]);

        return redirect('/login?email='.rawurlencode($user->email))->with('status', 'Password changed. Sign in with your new password.');
    }

    private function verifiedUser(Request $request): ?User
    {
        $verified = $request->session()->get(self::VERIFIED);
        if (! is_array($verified) || ($verified['until'] ?? 0) < now()->timestamp) {
            return null;
        }

        return User::whereKey($verified['id'] ?? 0)->where('active', true)->first();
    }
}
