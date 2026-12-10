<?php

namespace App\Services;

use App\Mcp\McpClients;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;

class McpApps
{
    public const TOKEN_GENERATION = 'mcp.token_generation';

    /** @return list<array{id: string, name: string, destination: string|null, connected_at: string, last_authorized_at: string, can_send: bool}> */
    public function connected(User $user): array
    {
        $tokens = $this->activeTokens($user->id)
            ->selectRaw('client_id, min(created_at) as connected_at, max(created_at) as last_authorized_at')
            ->groupBy('client_id')->get()->keyBy('client_id');
        if ($tokens->isEmpty()) {
            return [];
        }
        $permissions = DB::table('mcp_app_permissions')->where('user_id', $user->id)->pluck('can_send', 'client_id');

        return array_values(Client::whereIn('id', $tokens->keys())->where('revoked', false)->orderBy('name')->get()
            ->map(fn (Client $client): array => [
                'id' => (string) $client->getKey(),
                'name' => $client->name,
                'destination' => McpClients::destination($client->redirect_uris[0] ?? null),
                'connected_at' => (string) $tokens[$client->getKey()]->connected_at,
                'last_authorized_at' => (string) $tokens[$client->getKey()]->last_authorized_at,
                'can_send' => (bool) ($permissions[$client->getKey()] ?? false),
            ])->all());
    }

    public function canSend(User $user, ?string $clientId): bool
    {
        return $clientId !== null && (bool) DB::table('mcp_app_permissions')->where('user_id', $user->id)->where('client_id', $clientId)->value('can_send');
    }

    public function setSend(User $user, string $clientId, bool $allowed): void
    {
        DB::transaction(function () use ($user, $clientId, $allowed) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->activeTokens($user->id)->where('client_id', $clientId)->exists(), 404, 'This app is not connected.');
            DB::table('mcp_app_permissions')->upsert(
                [['user_id' => $user->id, 'client_id' => $clientId, 'can_send' => $allowed, 'created_at' => now(), 'updated_at' => now()]],
                ['user_id', 'client_id'], ['can_send', 'updated_at'],
            );
            $this->audit($user, $allowed ? 'mcp.app_send_enabled' : 'mcp.app_send_disabled', $clientId);
        });
    }

    public function disconnect(User $user, string $clientId): void
    {
        DB::transaction(function () use ($user, $clientId) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->revoke($user->id, $clientId);
            DB::table('mcp_app_permissions')->where('user_id', $user->id)->where('client_id', $clientId)->delete();
            $this->audit($user, 'mcp.app_disconnected', $clientId);
        });
    }

    public function revokeAll(int $userId): void
    {
        $this->revoke($userId);
        DB::table('mcp_app_permissions')->where('user_id', $userId)->delete();
    }

    // Registration is open by design, so apps that never got an approval are removed instead of capping registrations for everyone.
    public function pruneUnusedClients(): int
    {
        $stale = DB::table('oauth_clients as clients')->whereNull('clients.owner_id')->where('clients.created_at', '<', now()->subDay())
            ->whereNotExists(fn ($query) => $query->from('oauth_access_tokens')->whereColumn('oauth_access_tokens.client_id', 'clients.id'))
            ->whereNotExists(fn ($query) => $query->from('oauth_auth_codes')->whereColumn('oauth_auth_codes.client_id', 'clients.id'))
            ->orderBy('clients.created_at')->limit(500)->pluck('clients.id');

        DB::table('mcp_token_generations')->where('created_at', '<', now()->subDays(2))->delete();

        return $stale->isEmpty() ? 0 : DB::table('oauth_clients')->whereIn('id', $stale)->delete();
    }

    public function audit(User $user, string $action, ?string $clientId, ?string $subject = null): void
    {
        $target = trim('oauth-client:'.($clientId ?? 'unknown').' '.($subject ?? ''));
        DB::table('audit_events')->insert(['user_id' => $user->id, 'action' => $action, 'target' => $target, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function currentGeneration(): int
    {
        return (int) DB::table('mcp_revocations')->max('id');
    }

    public function recordTokenGeneration(string $tokenId): void
    {
        $generation = app()->bound(self::TOKEN_GENERATION) ? (int) app(self::TOKEN_GENERATION) : $this->currentGeneration();
        DB::table('mcp_token_generations')->insertOrIgnore(['token_id' => $tokenId, 'generation' => $generation, 'created_at' => now()]);
    }

    // A refresh that started before a revocation can still store new tokens after it; each token keeps the last revocation its request had seen.
    public function tokenIsCurrent(int $userId, string $tokenId, string $clientId): bool
    {
        $generation = (int) DB::table('mcp_token_generations')->where('token_id', $tokenId)->value('generation');

        return ! DB::table('mcp_revocations')->where('user_id', $userId)->where('id', '>', $generation)
            ->where(fn ($query) => $query->whereNull('client_id')->orWhere('client_id', $clientId))->exists();
    }

    private function revoke(int $userId, ?string $clientId = null): void
    {
        DB::table('mcp_revocations')->insert(['user_id' => $userId, 'client_id' => $clientId, 'created_at' => now()]);
        $tokens = DB::table('oauth_access_tokens')->where('user_id', $userId)->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId));
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
        $tokens->update(['revoked' => true, 'updated_at' => now()]);
        DB::table('oauth_auth_codes')->where('user_id', $userId)->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))->update(['revoked' => true]);
    }

    /** @return Builder */
    private function activeTokens(int $userId)
    {
        return DB::table('oauth_access_tokens as tokens')->where('tokens.user_id', $userId)->where('tokens.revoked', false)
            ->where(fn ($query) => $query->where('tokens.expires_at', '>', now())->orWhereExists(fn ($refresh) => $refresh->from('oauth_refresh_tokens')
                ->whereColumn('oauth_refresh_tokens.access_token_id', 'tokens.id')->where('oauth_refresh_tokens.revoked', false)
                ->where('oauth_refresh_tokens.expires_at', '>', now())));
    }
}
