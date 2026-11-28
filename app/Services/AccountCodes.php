<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class AccountCodes
{
    public const MINUTES = 10;

    public const ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    public const HOURLY_FAILURES = 10;

    public const HOURLY_CODES = 5;

    public function __construct(private SystemMailer $mailer) {}

    /** @return 'sent'|'wait'|'unavailable' */
    public function issue(User $user, string $purpose, string $recipient, ?string $target = null): string
    {
        if ($this->locked($user, $purpose)) {
            return 'wait';
        }
        $existing = DB::table('account_codes')->where('user_id', $user->id)->where('purpose', $purpose)->first();
        if ($existing && now()->subSeconds(self::RESEND_SECONDS)->lt($existing->updated_at)) {
            return 'wait';
        }
        $issued = 'account-code-issues:'.$user->id.':'.$purpose;
        if (RateLimiter::tooManyAttempts($issued, self::HOURLY_CODES)) {
            return 'wait';
        }
        RateLimiter::hit($issued, 3600);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::table('account_codes')->updateOrInsert(['user_id' => $user->id, 'purpose' => $purpose], [
            'code_hash' => $this->hash($user, $purpose, $code), 'target' => $target === null ? null : encrypt($target),
            'attempts' => 0, 'expires_at' => now()->addMinutes(self::MINUTES), 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$subject, $intro] = match ($purpose) {
            'reset' => ['Your WebMail password reset code', 'Use this code to reset the password for '.$user->email.' in WebMail.'],
            default => ['Confirm your WebMail recovery email', 'Use this code to add this address as the recovery email for '.$user->email.' in WebMail.'],
        };
        $text = "$intro\n\n$code\n\nThe code expires in ".self::MINUTES." minutes. If you didn't ask for it, ignore this email; nothing changes without the code.";
        if (! $this->mailer->send($recipient, $subject, $text)) {
            DB::table('account_codes')->where('user_id', $user->id)->where('purpose', $purpose)->delete();

            return 'unavailable';
        }

        return 'sent';
    }

    /** Returns false for a wrong or expired code, otherwise the stored target (or true when none). */
    public function consume(User $user, string $purpose, string $code): string|bool
    {
        if ($this->locked($user, $purpose)) {
            return false;
        }

        return DB::transaction(function () use ($user, $purpose, $code) {
            $row = DB::table('account_codes')->where('user_id', $user->id)->where('purpose', $purpose)->lockForUpdate()->first();
            if (! $row || now()->gte($row->expires_at) || $row->attempts >= self::ATTEMPTS) {
                return false;
            }
            if (! hash_equals($row->code_hash, $this->hash($user, $purpose, $code))) {
                DB::table('account_codes')->where('id', $row->id)->increment('attempts');
                RateLimiter::hit($this->failureKey($user, $purpose), 3600);

                return false;
            }
            DB::table('account_codes')->where('id', $row->id)->delete();

            return $row->target === null ? true : decrypt($row->target);
        });
    }

    private function locked(User $user, string $purpose): bool
    {
        return RateLimiter::tooManyAttempts($this->failureKey($user, $purpose), self::HOURLY_FAILURES);
    }

    private function failureKey(User $user, string $purpose): string
    {
        return 'account-code-failures:'.$user->id.':'.$purpose;
    }

    private function hash(User $user, string $purpose, string $code): string
    {
        return hash_hmac('sha256', $user->id.'|'.$purpose.'|'.$code, (string) config('app.key'));
    }
}
