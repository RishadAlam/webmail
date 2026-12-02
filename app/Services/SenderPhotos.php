<?php

namespace App\Services;

use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Sender pictures for authenticated mail, like Gmail's: a BIMI brand logo, else a Gravatar.
 * Only mail whose DMARC result from the receiving server passed for the From domain gets one,
 * so a spoofed sender never borrows a brand's logo. Lookups run from the cron after delivery,
 * never when mail is opened, so a sender's DNS or logo host cannot learn when it was read.
 */
class SenderPhotos
{
    public const MAX_SVG_BYTES = 32768;

    public const MAX_IMAGE_BYTES = 65536;

    private const FOUND_DAYS = 30;

    private const MISSING_DAYS = 7;

    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp'];

    public function __construct(private DnsLookup $dns) {}

    /** This row's data holds the id of the last message prefetch checked. */
    public const CURSOR_KEY = '#cursor';

    /**
     * Reads the cache only: opening mail never triggers a lookup.
     *
     * @return array{mime: string, data: string}|null
     */
    public function forMessage(Message $message): ?array
    {
        $keys = $this->keys($message);
        if ($keys === null) {
            return null;
        }
        foreach ($keys as $key) {
            $data = DB::table('sender_photos')->where('key', $key)->whereNotNull('mime')->first(['mime', 'data']);
            if ($data) {
                return ['mime' => (string) $data->mime, 'data' => (string) base64_decode((string) $data->data, true)];
            }
        }

        return null;
    }

    /** Looks up senders of newly delivered mail, oldest first, within a time budget. Returns how many messages it checked. */
    public function prefetch(int $limit = 25, float $budgetSeconds = 20): int
    {
        if (! config('webmail.sender_photos')) {
            return 0;
        }
        $deadline = microtime(true) + $budgetSeconds;
        $cursor = DB::table('sender_photos')->where('key', self::CURSOR_KEY)->value('data');
        // The first run starts at recent mail instead of looking up every sender in the archive.
        $after = $cursor !== null ? (int) $cursor : max(0, (int) Message::max('id') - $limit);
        $checked = 0;
        foreach (Message::where('id', '>', $after)->where('folder', '!=', 'sent')->orderBy('id')->limit($limit)->get() as $message) {
            if (microtime(true) >= $deadline) {
                break;
            }
            [$bimi, $gravatar] = $this->keys($message) ?? [null, null];
            if ($bimi && $gravatar && ! $this->cached($bimi, fn () => $this->bimi(substr($bimi, 2)))) {
                $this->cached($gravatar, fn () => $this->gravatar(substr($gravatar, 2)));
            }
            $after = $message->id;
            $checked++;
        }
        DB::table('sender_photos')->upsert([['key' => self::CURSOR_KEY, 'mime' => null, 'data' => (string) $after, 'checked_at' => now()]], ['key'], ['data', 'checked_at']);

        return $checked;
    }

    /** @return array{0: string, 1: string}|null */
    private function keys(Message $message): ?array
    {
        if (! config('webmail.sender_photos') || $message->folder === 'sent') {
            return null;
        }
        $email = strtolower(trim((string) $message->from_email));
        $domain = $this->authenticatedDomain((string) $message->raw_mime, $email);

        return $domain === null ? null : ['b:'.$domain, 'g:'.hash('sha256', $email)];
    }

    /**
     * The From domain when the receiving server's own result says DMARC passed for it.
     * Receivers prepend their headers, so the first Received line must be the trusted
     * receiver's, and only results above it are its own; anything lower may be the sender's.
     */
    public function authenticatedDomain(string $raw, string $fromEmail): ?string
    {
        $domain = strtolower((string) substr(strrchr($fromEmail, '@') ?: '', 1));
        if ($domain === '' || ! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
            return null;
        }
        $head = preg_split("/\r?\n\r?\n/", $raw, 2)[0] ?? '';
        $lines = preg_split("/\r?\n/", (string) preg_replace("/\r?\n[ \t]+/", ' ', $head)) ?: [];
        $trusted = array_values(array_map('strtolower', (array) config('webmail.trusted_authserv_ids', ['mx.cloudflare.net'])));
        $results = [];
        foreach ($lines as $line) {
            if (preg_match('/^received:/i', $line)) {
                if (! preg_match('/^received:.*?\sby\s+([a-z0-9.-]+)/i', $line, $by) || ! in_array(strtolower($by[1]), $trusted, true)) {
                    return null;
                }
                foreach ($results as $result) {
                    if ($this->dmarcPassFor($result, $trusted, $domain)) {
                        return $domain;
                    }
                }

                return null;
            }
            if (preg_match('/^(?:arc-)?authentication-results:\s*(.*)$/i', $line, $value)) {
                $results[] = $value[1];
            }
        }

        return null;
    }

    /** @param  list<string>  $trusted */
    private function dmarcPassFor(string $result, array $trusted, string $domain): bool
    {
        $parts = array_map('trim', explode(';', $result));
        if (preg_match('/^i=\d+$/i', $parts[0])) {
            array_shift($parts);
        }
        $authserv = strtolower((string) preg_replace('/\s.*$/', '', $parts[0] ?? ''));
        if (! in_array($authserv, $trusted, true)) {
            return false;
        }
        foreach ($parts as $part) {
            if (preg_match('/^dmarc=pass\b.*\bheader\.from=([^\s;]+)/i', $part, $from)) {
                return strtolower(trim($from[1], '"')) === $domain;
            }
        }

        return false;
    }

    /**
     * @param  callable(): (array{mime: string, data: string}|null)  $fetch
     * @return array{mime: string, data: string}|null
     */
    private function cached(string $key, callable $fetch): ?array
    {
        $row = DB::table('sender_photos')->where('key', $key)->first();
        if ($row && now()->subDays($row->data ? self::FOUND_DAYS : self::MISSING_DAYS)->lt($row->checked_at)) {
            return $row->data ? ['mime' => (string) $row->mime, 'data' => (string) base64_decode((string) $row->data, true)] : null;
        }
        $checkedAt = now();
        try {
            $photo = $fetch();
        } catch (\Throwable $error) {
            report($error);
            $photo = null;
            // A failed lookup is retried after a day instead of a week.
            $checkedAt = now()->subDays(self::MISSING_DAYS - 1);
        }
        DB::table('sender_photos')->upsert([[
            'key' => $key, 'mime' => $photo['mime'] ?? null, 'data' => $photo ? base64_encode($photo['data']) : null, 'checked_at' => $checkedAt,
        ]], ['key'], ['mime', 'data', 'checked_at']);

        return $photo;
    }

    /** @return array{mime: string, data: string}|null */
    private function bimi(string $domain): ?array
    {
        $labels = explode('.', $domain);
        $candidates = array_unique([$domain, implode('.', array_slice($labels, -2))]);
        foreach ($candidates as $candidate) {
            foreach ($this->dns->txt('default._bimi.'.$candidate) as $record) {
                if (! preg_match('/^\s*v=BIMI1\s*;/i', $record) || ! preg_match('/(?:^|;)\s*l=([^;\s]+)/i', $record, $location)) {
                    continue;
                }
                $svg = $this->fetchPublic($location[1], self::MAX_SVG_BYTES);

                return $svg !== null && $this->safeSvg($svg) ? ['mime' => 'image/svg+xml', 'data' => $svg] : null;
            }
        }

        return null;
    }

    /** @return array{mime: string, data: string}|null */
    private function gravatar(string $hash): ?array
    {
        $response = Http::timeout(4)->connectTimeout(3)->withoutRedirecting()
            ->get('https://gravatar.com/avatar/'.$hash, ['s' => 96, 'd' => '404']);
        if (! $response->ok() || strlen($response->body()) > self::MAX_IMAGE_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($response->body());
        $type = $info[2] ?? null;

        return $info && isset(self::IMAGE_TYPES[$type]) ? ['mime' => self::IMAGE_TYPES[$type], 'data' => $response->body()] : null;
    }

    /** HTTPS only, public addresses only, pinned to the checked address, no redirects, bounded size. */
    private function fetchPublic(string $url, int $maxBytes): ?string
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443) || filter_var($host, FILTER_VALIDATE_IP) || strlen($url) > 500) {
            return null;
        }
        $addresses = $this->dns->addresses($host);
        $public = array_filter($addresses, fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false);
        if ($addresses === [] || count($public) !== count($addresses)) {
            return null;
        }
        $ip = (string) reset($public);
        $pinned = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $response = Http::timeout(4)->connectTimeout(3)->withoutRedirecting()->withOptions([
            'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$pinned]],
            'progress' => function (int $total, int $downloaded) use ($maxBytes) {
                if ($total > $maxBytes || $downloaded > $maxBytes) {
                    throw new \RuntimeException('Sender photo is larger than allowed.');
                }
            },
        ])->get($url);

        return $response->ok() && strlen($response->body()) <= $maxBytes ? $response->body() : null;
    }

    /** BIMI logos are SVG Tiny PS: no scripts, no external references, no entity tricks. */
    public function safeSvg(string $svg): bool
    {
        return strlen($svg) <= self::MAX_SVG_BYTES
            && preg_match('/<svg[\s>]/i', $svg) === 1
            && preg_match('/<script|<foreignobject|<!entity|<!doctype|javascript:|@import|\son[a-z]+\s*=|(?:xlink:)?href\s*=\s*["\']\s*(?!#)|url\(\s*["\']?\s*(?!#)/i', $svg) === 0;
    }
}
