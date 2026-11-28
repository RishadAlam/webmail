<?php

namespace App\Services;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

class TrustedDevices
{
    public const COOKIE = 'webmail_device';

    public const DAYS = 30;

    public function recognizes(Request $request, User $user): bool
    {
        $token = $this->token($request);
        if ($token === null) {
            return false;
        }
        $device = TrustedDevice::where('user_id', $user->id)->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())->first();
        $device?->forceFill(['last_used_at' => now()])->save();

        return $device !== null;
    }

    public function trust(Request $request, User $user): void
    {
        $token = $this->token($request) ?? bin2hex(random_bytes(32));
        TrustedDevice::updateOrCreate(
            ['user_id' => $user->id, 'token_hash' => hash('sha256', $token)],
            ['label' => $this->label((string) $request->userAgent()), 'last_used_at' => now(), 'expires_at' => now()->addDays(self::DAYS)],
        );
        TrustedDevice::where('user_id', $user->id)->where('expires_at', '<=', now())->delete();
        Cookie::queue(Cookie::make(self::COOKIE, $token, self::DAYS * 24 * 60, '/', null, (bool) config('session.secure'), true, false, 'lax'));
    }

    public function forget(User $user): void
    {
        TrustedDevice::where('user_id', $user->id)->delete();
    }

    public function forgetOthers(Request $request, User $user): void
    {
        $token = $this->token($request);
        TrustedDevice::where('user_id', $user->id)
            ->when($token !== null, fn ($query) => $query->where('token_hash', '!=', hash('sha256', (string) $token)))->delete();
    }

    public function isCurrent(Request $request, TrustedDevice $device): bool
    {
        $token = $this->token($request);

        return $token !== null && hash_equals($device->token_hash, hash('sha256', $token));
    }

    private function token(Request $request): ?string
    {
        $token = $request->cookie(self::COOKIE);

        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1 ? $token : null;
    }

    private function label(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone'), str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'unknown system',
        };

        return "$browser on $system";
    }
}
