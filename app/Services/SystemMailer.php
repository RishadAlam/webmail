<?php

namespace App\Services;

use App\Providers\Mail\OutboundMailProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SystemMailer
{
    public function __construct(private OutboundMailProvider $provider, private UsageService $usage) {}

    /** Sends one account email (such as a sign-in code) inside the shared recipient allowance. */
    public function send(string $to, string $subject, string $text): bool
    {
        $snapshot = $this->usage->snapshot();
        $id = (string) Str::uuid();
        $reserved = DB::transaction(function () use ($to, $id, $snapshot) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            if (DB::table('suppressions')->where('email', strtolower($to))->exists() || ! $this->usage->allowance(1, $snapshot)) {
                return false;
            }
            DB::table('quota_ledger')->insert(['intent_id' => $id, 'recipients' => 1, 'created_at' => now()]);

            return true;
        }, 3);
        if (! $reserved) {
            return false;
        }
        $payload = ['from' => 'WebMail <no-reply@'.config('webmail.domain').'>', 'to' => [$to], 'subject' => $subject, 'text' => $text,
            'tags' => [['name' => 'webmail_system', 'value' => 'account']]];
        try {
            $outcome = $this->provider->send($payload, 'webmail/system/'.$id);
        } catch (\Throwable) {
            return false;
        }

        return $outcome['status'] === 'accepted';
    }
}
