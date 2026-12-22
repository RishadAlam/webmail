<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminMailboxes
{
    public function __construct(private MailDomains $domains) {}

    /** @return array{domain:string, domains:list<string>, max_users:int, max_mailboxes:int, max_addresses:int, min_mailbox_bytes:int, max_mailbox_bytes:int} */
    public function limits(): array
    {
        return [
            'domain' => $this->domains->primary(), 'domains' => $this->domains->all(), 'max_users' => 5, 'max_mailboxes' => 10,
            'max_addresses' => 100, 'min_mailbox_bytes' => 1048576,
            'max_mailbox_bytes' => min(26214400, (int) config('webmail.mailbox_bytes')),
        ];
    }

    /** @param array{name:string, address:string, password:string, domain?:string|null} $data */
    public function createMember(User $actor, array $data): void
    {
        DB::transaction(function () use ($actor, $data) {
            $this->lock();
            abort_if(User::count() >= $this->limits()['max_users'], 422, 'This pilot supports five users. No provider upgrade will be requested.');
            $email = $this->availableAddress($data['address'], $data['domain'] ?? null, 'person');
            $this->mailboxCapacity();
            $quota = $this->limits()['max_mailbox_bytes'];
            $this->validateQuota($quota);
            $user = User::create(['name' => $data['name'], 'email' => $email, 'password' => $data['password']]);
            $box = Mailbox::create(['name' => $data['name'], 'email' => $email, 'quota_bytes' => $quota]);
            $box->users()->attach($user, ['can_send' => true]);
            Address::create(['mailbox_id' => $box->id, 'email' => $email, 'enabled' => true, 'active' => true, 'directory_status' => 'pending']);
            $this->audit($actor, 'user.created', (string) $user->id);
        }, 3);
    }

    /** @param array{name:string, address:string, user_id:int, can_send:bool, quota_bytes:int, domain?:string|null} $data */
    public function createMailbox(User $actor, array $data): Mailbox
    {
        return DB::transaction(function () use ($actor, $data) {
            $this->lock();
            $member = User::whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
            $own = $member->id === $actor->id && $this->ownAddress($actor, $data['address'], $data['domain'] ?? null);
            if (! $own) {
                $this->manageableMember($actor, $member);
            }
            abort_unless($member->active, 422, 'Choose an active member for the new mailbox.');
            abort_if($own && $member->mailboxes()->exists(), 422, 'You already belong to a mailbox.');
            $email = $this->availableAddress($data['address'], $data['domain'] ?? null, 'mailbox', $own ? $actor->email : null);
            $this->mailboxCapacity();
            $this->validateQuota($data['quota_bytes']);
            $box = Mailbox::create(['name' => $data['name'], 'email' => $email, 'quota_bytes' => $data['quota_bytes']]);
            $box->users()->attach($member, ['can_send' => $data['can_send']]);
            Address::create(['mailbox_id' => $box->id, 'email' => $email, 'enabled' => true, 'active' => true, 'directory_status' => 'pending']);
            $this->audit($actor, 'mailbox.created', (string) $box->id);

            return $box;
        }, 3);
    }

    public function quota(User $actor, Mailbox $mailbox, int $bytes): void
    {
        DB::transaction(function () use ($actor, $mailbox, $bytes) {
            $this->lock();
            $box = Mailbox::whereKey($mailbox->id)->lockForUpdate()->firstOrFail();
            $this->validateQuota($bytes, $box);
            $box->update(['quota_bytes' => $bytes]);
            $this->audit($actor, 'mailbox.quota_changed', (string) $box->id);
        }, 3);
    }

    public function addAlias(User $actor, Mailbox $mailbox, string $localPart, ?string $domain = null): Address
    {
        return DB::transaction(function () use ($actor, $mailbox, $localPart, $domain) {
            $this->lock();
            $box = Mailbox::whereKey($mailbox->id)->lockForUpdate()->firstOrFail();
            $email = $this->availableAddress($localPart, $domain);
            $alias = Address::create(['mailbox_id' => $box->id, 'email' => $email, 'enabled' => true,
                'active' => $box->users()->where('active', true)->exists(), 'directory_status' => 'pending']);
            $this->audit($actor, 'address.created', (string) $alias->id);

            return $alias;
        }, 3);
    }

    public function alias(User $actor, Mailbox $mailbox, Address $address, bool $enabled): void
    {
        DB::transaction(function () use ($actor, $mailbox, $address, $enabled) {
            $this->lock();
            $box = Mailbox::whereKey($mailbox->id)->lockForUpdate()->firstOrFail();
            $alias = Address::whereKey($address->id)->where('mailbox_id', $box->id)->lockForUpdate()->firstOrFail();
            abort_if(! $enabled && User::where('email', $alias->email)->where(fn ($query) => $query->where('role', 'owner')->orWhere('id', $actor->id))->exists(),
                422, 'The owner or current administrator address cannot be disabled here.');
            $alias->update(['enabled' => $enabled, 'active' => $enabled && $box->users()->where('active', true)->exists(), 'directory_status' => 'pending']);
            $this->audit($actor, $enabled ? 'address.enabled' : 'address.disabled', (string) $alias->id);
        }, 3);
    }

    public function membership(User $actor, Mailbox $mailbox, User $user, bool $present, bool $canSend): void
    {
        DB::transaction(function () use ($actor, $mailbox, $user, $present, $canSend) {
            $this->lock();
            $member = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->manageableMember($actor, $member);
            $box = Mailbox::whereKey($mailbox->id)->lockForUpdate()->firstOrFail();
            if ($present) {
                $box->users()->syncWithoutDetaching([$member->id => ['can_send' => $canSend]]);
            } else {
                $box->users()->detach($member->id);
            }
            $this->refreshRecipients($box);
            $this->audit($actor, 'mailbox.membership_changed', $box->id.':'.$member->id);
        }, 3);
    }

    public function revokeSessions(User $actor, User $user, ?string $password = null): void
    {
        DB::transaction(function () use ($actor, $user, $password) {
            $this->lock();
            $member = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->manageableMember($actor, $member);
            $member->setRememberToken(Str::random(60));
            $member->auth_version = $member->auth_version + 1;
            if ($password !== null) {
                $member->password = $password;
            }
            $member->save();
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $member->id)->delete();
            DB::table('trusted_devices')->where('user_id', $member->id)->delete();
            app(McpApps::class)->revokeAll($member->id);
            $this->audit($actor, $password === null ? 'user.sessions_revoked' : 'user.password_reset', (string) $member->id);
        }, 3);
    }

    public function recoveryEmail(User $actor, User $user, ?string $email): void
    {
        DB::transaction(function () use ($actor, $user, $email) {
            $this->lock();
            $member = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->manageableMember($actor, $member);
            $member->forceFill(['recovery_email' => $email, 'recovery_email_verified_at' => $email === null ? null : now()])->save();
            $this->audit($actor, $email === null ? 'user.recovery_email_removed' : 'user.recovery_email_set', (string) $member->id);
        }, 3);
    }

    /** Caller holds quota_lock while changing account/membership state. */
    public function refreshRecipients(Mailbox $box): void
    {
        $receiving = $box->users()->where('active', true)->exists();
        Address::where('mailbox_id', $box->id)->update(['active' => $receiving ? DB::raw('enabled') : false, 'directory_status' => 'pending']);
    }

    private function manageableMember(User $actor, User $member): void
    {
        abort_if($member->id === $actor->id || $member->role !== 'member', 422,
            'Only another member can be changed here. Owner and administrator access is protected.');
    }

    private function mailboxCapacity(): void
    {
        abort_if(Mailbox::count() >= $this->limits()['max_mailboxes'], 422, 'This pilot supports at most ten mailboxes.');
    }

    private function ownAddress(User $actor, string $localPart, ?string $domain): bool
    {
        return strtolower($actor->email) === strtolower($localPart.'@'.($domain ?? $this->domains->primary()));
    }

    /** @param 'person'|'mailbox'|'alias' $purpose */
    private function availableAddress(string $localPart, ?string $domain = null, string $purpose = 'alias', ?string $ownLogin = null): string
    {
        $domain = strtolower(trim($domain ?? $this->domains->primary()));
        abort_if($this->domains->all() === [], 503, 'Configure the WebMail receiving domain before adding addresses.');
        abort_unless($this->domains->owns($domain), 422, 'Choose one of the WebMail domains.');
        abort_unless(preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/D', $localPart) === 1, 422, 'Use an explicit local address.');
        $email = $localPart.'@'.$domain;
        abort_if(strlen($email) > 254, 422, 'That address is too long.');
        abort_if(Address::count() >= $this->limits()['max_addresses'], 422, 'This pilot supports at most 100 receiving addresses, including disabled addresses.');
        $this->ensureUnused($email, $ownLogin, $purpose);

        return $email;
    }

    /** @param 'person'|'mailbox'|'alias' $purpose */
    private function ensureUnused(string $email, ?string $ownLogin, string $purpose): void
    {
        $mailboxId = Address::where('email', $email)->value('mailbox_id') ?? Mailbox::where('email', $email)->value('id');
        if ($mailboxId !== null) {
            $name = (string) Mailbox::whereKey($mailboxId)->value('name');
            abort(422, match ($purpose) {
                'person' => "$email belongs to the $name mailbox. Create this person with their own address, then turn on Read mail and Send mail for them in $name.",
                'mailbox' => "$email already belongs to the $name mailbox. To share it, turn on Read mail and Send mail for this person in $name instead.",
                'alias' => "$email already belongs to the $name mailbox.",
            });
        }
        abort_if(User::where('email', $email)->when($ownLogin !== null, fn ($query) => $query->where('email', '!=', $ownLogin))->exists(),
            422, "$email is already another person’s sign-in address.");
    }

    private function validateQuota(int $bytes, ?Mailbox $box = null): void
    {
        $limits = $this->limits();
        abort_if($bytes < $limits['min_mailbox_bytes'] || $bytes > $limits['max_mailbox_bytes'], 422, 'Mailbox allocation must be between 1 MiB and the configured free-pilot maximum.');
        abort_if($box && $bytes < $box->used_bytes, 422, 'The allocation cannot be lower than the mailbox data already retained.');
        $allocated = (int) Mailbox::sum('quota_bytes') - (int) ($box->quota_bytes ?? 0) + $bytes;
        abort_if($allocated > min(367001600, (int) config('webmail.organization_bytes')), 422, 'Mailbox allocations would exceed the organization storage budget.');
    }

    private function lock(): void
    {
        DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
    }

    private function audit(User $actor, string $action, string $target): void
    {
        DB::table('audit_events')->insert(['user_id' => $actor->id, 'action' => $action, 'target' => $target, 'created_at' => now(), 'updated_at' => now()]);
    }
}
