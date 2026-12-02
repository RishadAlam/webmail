<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Session\Session;

/** Accounts that completed sign-in in this browser session, so the person can switch between them. */
class SignedInAccounts
{
    public const KEY = 'webmail.accounts';

    public const LIMIT = 5;

    public function __construct(private Session $session) {}

    public function remember(User $user): void
    {
        $accounts = $this->raw();
        unset($accounts[$user->id]);
        $accounts = [$user->id => ['mfa' => $this->session->get('webmail.mfa_user') === $user->id, 'hash' => $user->getAuthPassword(), 'version' => (int) $user->auth_version]] + $accounts;
        $this->session->put(self::KEY, array_slice($accounts, 0, self::LIMIT, true));
    }

    public function forget(int $id): void
    {
        $accounts = $this->raw();
        unset($accounts[$id]);
        $this->session->put(self::KEY, $accounts);
    }

    /** The account when this session may switch to it without signing in again. */
    public function usable(int $id): ?User
    {
        $entry = $this->raw()[$id] ?? null;
        $user = $entry ? User::find($id) : null;
        if (! $user || ! $user->active || ! hash_equals((string) $entry['hash'], (string) $user->getAuthPassword())
            || ($entry['version'] ?? -1) !== (int) $user->auth_version
            || ($user->two_factor_confirmed_at !== null && ! $entry['mfa'])) {
            $this->forget($id);

            return null;
        }

        return $user;
    }

    public function verifiedSecondFactor(int $id): bool
    {
        return (bool) ($this->raw()[$id]['mfa'] ?? false);
    }

    /** @return list<array{id:int, name:string, email:string, avatar_url:string|null}> */
    public function list(): array
    {
        $ids = array_keys($this->raw());
        if ($ids === []) {
            return [];
        }
        $users = User::whereIn('id', $ids)->where('active', true)->get(['id', 'name', 'email', 'avatar_version'])->keyBy('id');

        return array_values(array_filter(array_map(fn ($id) => isset($users[$id])
            ? ['id' => (int) $id, 'name' => $users[$id]->name, 'email' => $users[$id]->email, 'avatar_url' => $users[$id]->avatar_url] : null, $ids)));
    }

    /** @return array<int, array{mfa:bool, hash:string, version?:int}> */
    private function raw(): array
    {
        $accounts = $this->session->get(self::KEY, []);

        return is_array($accounts) ? $accounts : [];
    }
}
