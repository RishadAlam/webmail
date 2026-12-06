<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The receiving domains WebMail serves: MAIL_DOMAIN is always the primary one, and administrators
 * may add more. WebMail sets no limit on their number; provider plans may.
 */
class MailDomains
{
    private const SYNTAX = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D';

    public static function validSyntax(string $domain): bool
    {
        return strlen($domain) <= 253 && filter_var($domain, FILTER_VALIDATE_IP) === false && preg_match(self::SYNTAX, $domain) === 1;
    }

    public static function publicDomain(string $domain): bool
    {
        $domain = strtolower($domain);
        if (! self::validSyntax($domain)) {
            return false;
        }
        // IANA special-use names plus private/internal namespace conventions.
        foreach (['alt', 'arpa', 'example', 'example.com', 'example.net', 'example.org', 'internal', 'invalid', 'local', 'localhost', 'onion', 'test'] as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.'.$reserved)) {
                return false;
            }
        }

        return true;
    }

    public function primary(): string
    {
        return strtolower(trim((string) config('webmail.domain')));
    }

    /** @return list<string> The primary domain first when it is usable, then the added domains by name. */
    public function all(): array
    {
        $primary = $this->primary();
        $added = Schema::hasTable('domains') ? Domain::orderBy('name')->pluck('name')->all() : [];

        return array_values(array_unique([...(self::validSyntax($primary) ? [$primary] : []), ...$added]));
    }

    public function owns(string $domain): bool
    {
        return in_array(strtolower(trim($domain)), $this->all(), true);
    }

    public function ownsAddress(string $email): bool
    {
        $at = strrpos($email, '@');

        return $at !== false && $this->owns(substr($email, $at + 1));
    }

    public function add(User $actor, string $name): Domain
    {
        $name = strtolower(trim($name));
        abort_unless(self::validSyntax($name), 422, 'Enter a domain name such as example.org, without https:// or an @.');
        abort_if(app()->isProduction() && ! self::publicDomain($name), 422, 'Use a public domain you own. Local, example and reserved names cannot receive mail.');

        return DB::transaction(function () use ($actor, $name) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            abort_if($this->owns($name), 422, 'WebMail already uses that domain.');
            $domain = Domain::create(['name' => $name]);
            $this->audit($actor, 'domain.added', $name);

            return $domain;
        }, 3);
    }

    public function remove(User $actor, Domain $domain): void
    {
        DB::transaction(function () use ($actor, $domain) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            $row = Domain::whereKey($domain->id)->lockForUpdate()->firstOrFail();
            abort_if($row->name === $this->primary(), 422, 'The main domain comes from MAIL_DOMAIN and cannot be removed here.');
            $pattern = '%@'.$row->name;
            abort_if(Address::whereRaw('lower(email) like ?', [$pattern])->exists() || Mailbox::whereRaw('lower(email) like ?', [$pattern])->exists()
                || User::whereRaw('lower(email) like ?', [$pattern])->exists(), 422, 'Remove or move the addresses on this domain first. Their mail is kept.');
            $row->delete();
            $this->audit($actor, 'domain.removed', $row->name);
        }, 3);
    }

    /** @return array<string, int> Receiving addresses per domain, including disabled ones. */
    public function addressCounts(): array
    {
        $counts = array_fill_keys($this->all(), 0);
        foreach (Address::pluck('email') as $email) {
            $domain = strtolower(substr((string) strrchr((string) $email, '@'), 1));
            if (isset($counts[$domain])) {
                $counts[$domain]++;
            }
        }

        return $counts;
    }

    private function audit(User $actor, string $action, string $target): void
    {
        DB::table('audit_events')->insert(['user_id' => $actor->id, 'action' => $action, 'target' => $target, 'created_at' => now(), 'updated_at' => now()]);
    }
}
