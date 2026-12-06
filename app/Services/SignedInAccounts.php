<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\RememberedAccount;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Accounts that completed sign-in in this browser, so the person can switch between them.
 * Session entries last as long as the session; accounts signed in with "Stay signed in" are
 * also kept on the device, so they survive session expiry and closing the app.
 */
class SignedInAccounts
{
    public const KEY = 'webmail.accounts';

    public const COOKIE = 'webmail_accounts';

    public const LIMIT = 5;

    /** Matches Laravel's remember-me cookie lifetime (576000 minutes). */
    public const DAYS = 400;

    public function __construct(private Session $session, private Request $request) {}

    /** @param  bool|null  $stay  true keeps the account on this device, false removes it, null only refreshes an existing device entry. */
    public function remember(User $user, ?bool $stay = null): void
    {
        $mfa = $this->session->get('webmail.mfa_user') === $user->id;
        $epoch = $mfa ? $this->secondFactorEpoch($user) : null;
        $accounts = $this->raw();
        unset($accounts[$user->id]);
        $accounts = [$user->id => ['mfa' => $mfa, 'mfa_epoch' => $epoch, 'hash' => $user->getAuthPassword(), 'version' => (int) $user->auth_version]] + $accounts;
        $this->session->put(self::KEY, array_slice($accounts, 0, self::LIMIT, true));

        match ($stay) {
            true => $this->keepOnDevice($user, $epoch),
            false => $this->onDevice()->where('user_id', $user->id)->delete(),
            null => $this->onDevice()->where('user_id', $user->id)
                ->update(['password_fingerprint' => $this->fingerprint($user), 'auth_version' => (int) $user->auth_version]),
        };
    }

    public function forget(int $id): void
    {
        $accounts = $this->raw();
        unset($accounts[$id]);
        $this->session->put(self::KEY, $accounts);
        $this->onDevice()->where('user_id', $id)->delete();
        $this->pushOnDevice()->where('user_id', $id)->delete();
    }

    public function forgetDevice(): void
    {
        $this->onDevice()->delete();
        $this->pushOnDevice()->delete();
        $this->session->forget(self::KEY);
        if ($this->deviceToken() !== null) {
            Cookie::queue(Cookie::forget(self::COOKIE));
        }
    }

    /** The account when this browser may switch to it without signing in again. */
    public function usable(int $id): ?User
    {
        $entry = $this->raw()[$id] ?? null;
        $row = $entry === null ? $this->deviceRow($id) : null;
        $user = $entry !== null || $row !== null ? User::find($id) : null;
        $valid = $user !== null && ($entry !== null ? $this->sessionEntryValid($user, $entry) : $this->deviceRowValid($user, $row));
        if (! $valid) {
            $this->forget($id);

            return null;
        }

        return $user;
    }

    public function verifiedSecondFactor(int $id): bool
    {
        return (bool) ($this->raw()[$id]['mfa'] ?? false);
    }

    /** Whether the account stays signed in on this device; extends its lifetime when it does. */
    public function staysSignedIn(User $user): bool
    {
        $row = $this->deviceRow($user->id);
        if ($row === null || ! $this->deviceRowValid($user, $row)) {
            return false;
        }
        $row->forceFill(['last_used_at' => now(), 'expires_at' => now()->addDays(self::DAYS)])->save();
        $this->queueDeviceCookie((string) $this->deviceToken());

        return true;
    }

    /** @return list<array{id:int, name:string, email:string, avatar_url:string|null}> */
    public function list(): array
    {
        $session = $this->raw();
        $rows = $this->deviceToken() === null ? collect() : $this->onDevice()->where('expires_at', '>', now())
            ->orderByDesc('last_used_at')->get()->keyBy('user_id');
        $ids = array_slice(array_values(array_unique([...array_keys($session), ...$rows->keys()->all()])), 0, self::LIMIT);
        if ($ids === []) {
            return [];
        }
        $users = User::whereIn('id', $ids)->where('active', true)->get()->keyBy('id');

        return array_values(array_filter(array_map(function ($id) use ($users, $session, $rows) {
            $user = $users[$id] ?? null;
            if ($user === null || (! isset($session[$id]) && ! $this->deviceRowValid($user, $rows[$id]))) {
                return null;
            }

            return ['id' => (int) $id, 'name' => $user->name, 'email' => $user->email, 'avatar_url' => $user->avatar_url];
        }, $ids)));
    }

    private function keepOnDevice(User $user, ?int $secondFactorEpoch): void
    {
        $token = bin2hex(random_bytes(32));
        $this->onDevice()->update(['device_hash' => hash('sha256', $token)]);
        $this->queueDeviceCookie($token);
        RememberedAccount::updateOrCreate(
            ['device_hash' => hash('sha256', $token), 'user_id' => $user->id],
            ['password_fingerprint' => $this->fingerprint($user), 'auth_version' => (int) $user->auth_version, 'mfa_epoch' => $secondFactorEpoch,
                'last_used_at' => now(), 'expires_at' => now()->addDays(self::DAYS)],
        );
        $this->onDevice()->where('expires_at', '<=', now())->delete();
        $keep = $this->onDevice()->orderByDesc('last_used_at')->limit(self::LIMIT)->pluck('id');
        $this->onDevice()->whereNotIn('id', $keep)->delete();
    }

    /** @param  array{mfa:bool, mfa_epoch?:int|null, hash:string, version?:int}  $entry */
    private function sessionEntryValid(User $user, array $entry): bool
    {
        return $user->active && hash_equals((string) $entry['hash'], (string) $user->getAuthPassword())
            && ($entry['version'] ?? -1) === (int) $user->auth_version
            && $this->secondFactorHolds($user, $entry['mfa'] ? ($entry['mfa_epoch'] ?? null) : null);
    }

    /** The hash of this browser's device token, when the account stays signed in here. */
    public function rememberedDeviceHash(User $user): ?string
    {
        $row = $this->deviceRow($user->id);

        return $row !== null && $this->deviceRowValid($user, $row) ? $row->device_hash : null;
    }

    public function deviceRowValid(User $user, RememberedAccount $row): bool
    {
        return $user->active && $row->expires_at->isFuture() && hash_equals($row->password_fingerprint, $this->fingerprint($user))
            && $row->auth_version === (int) $user->auth_version
            && $this->secondFactorHolds($user, $row->mfa_epoch);
    }

    /** A second step proves only the 2-Step setup it was completed for; turning 2-Step off and on starts a new one. */
    private function secondFactorHolds(User $user, ?int $provenEpoch): bool
    {
        $current = $this->secondFactorEpoch($user);

        return $current === null || $provenEpoch === $current;
    }

    private function secondFactorEpoch(User $user): ?int
    {
        return $user->two_factor_confirmed_at?->getTimestamp();
    }

    private function deviceRow(int $id): ?RememberedAccount
    {
        return $this->deviceToken() === null ? null : $this->onDevice()->where('user_id', $id)->first();
    }

    /** @return Builder<PushSubscription> */
    private function pushOnDevice(): Builder
    {
        $token = $this->deviceToken();

        return PushSubscription::where('device_hash', $token === null ? '' : hash('sha256', $token));
    }

    /** @return Builder<RememberedAccount> */
    private function onDevice(): Builder
    {
        $token = $this->deviceToken();

        return RememberedAccount::where('device_hash', $token === null ? '' : hash('sha256', $token));
    }

    private function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }

    private function deviceToken(): ?string
    {
        $queued = Cookie::queued(self::COOKIE);
        $token = $queued !== null ? $queued->getValue() : $this->request->cookie(self::COOKIE);

        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1 ? $token : null;
    }

    private function queueDeviceCookie(string $token): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $token, self::DAYS * 24 * 60, '/', null, (bool) config('session.secure'), true, false, 'lax'));
    }

    /** @return array<int, array{mfa:bool, mfa_epoch?:int|null, hash:string, version?:int}> */
    private function raw(): array
    {
        $accounts = $this->session->get(self::KEY, []);

        return is_array($accounts) ? $accounts : [];
    }
}
