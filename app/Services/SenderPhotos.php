<?php

namespace App\Services;

use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Sender pictures for authenticated mail, like Gmail's: a BIMI brand logo, else a Gravatar,
 * else the icon of the sender company's own website (never for free-mail providers).
 * Only mail whose DMARC result from the receiving server passed for the From domain gets one,
 * so a spoofed sender never borrows a brand's logo. Lookups run from the cron after delivery,
 * never when mail is opened, so a sender's DNS or logo host cannot learn when it was read.
 */
class SenderPhotos
{
    public const MAX_SVG_BYTES = 32768;

    public const MAX_IMAGE_BYTES = 65536;

    public const MAX_ICON_BYTES = 131072;

    public const MAX_PAGE_BYTES = 1572864;

    private const MIN_ICON_SIDE = 32;

    /** Senders on these providers are people, not companies: their website icon is the provider's logo. */
    private const FREE_MAIL = ['gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'yahoo.com', 'ymail.com',
        'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com', 'pm.me', 'gmx.com', 'gmx.net', 'mail.com', 'yandex.com',
        'yandex.ru', 'zoho.com', 'zohomail.com', 'hey.com', 'fastmail.com', 'tutanota.com', 'tuta.io', 'qq.com', '163.com', '126.com', 'rediffmail.com'];

    private const FOUND_DAYS = 30;

    private const MISSING_DAYS = 7;

    private const IMAGE_TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_GIF => 'image/gif', IMAGETYPE_WEBP => 'image/webp', IMAGETYPE_ICO => 'image/x-icon'];

    public function __construct(private DnsLookup $dns) {}

    /** This row's data holds the id of the last message prefetch checked. A new key re-checks recent mail. */
    public const CURSOR_KEY = '#cursor-v3';

    /** How far back a fresh cursor starts, so mail received before a new source still gets checked. */
    private const BACKFILL = 500;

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
        // A fresh cursor starts at recent mail instead of looking up every sender in the archive.
        $after = $cursor !== null ? (int) $cursor : max(0, (int) Message::max('id') - self::BACKFILL);
        $checked = 0;
        foreach (Message::where('id', '>', $after)->where('folder', '!=', 'sent')->orderBy('id')->limit($limit)->get() as $message) {
            if (microtime(true) >= $deadline) {
                break;
            }
            // Saved before the lookup, so a message that crashes the run is skipped next time instead of repeated.
            $this->saveCursor($message->id);
            foreach ($this->keys($message) ?? [] as $key) {
                if ($this->cached($key, fn () => $this->lookup($key))) {
                    break;
                }
            }
            $checked++;
        }

        return $checked;
    }

    private function saveCursor(int $messageId): void
    {
        DB::table('sender_photos')->upsert([['key' => self::CURSOR_KEY, 'mime' => null, 'data' => (string) $messageId, 'checked_at' => now()]], ['key'], ['data', 'checked_at']);
    }

    /**
     * Cache keys in order of preference.
     *
     * @return list<string>|null
     */
    private function keys(Message $message): ?array
    {
        if (! config('webmail.sender_photos') || $message->folder === 'sent') {
            return null;
        }
        $email = strtolower(trim((string) $message->from_email));
        $domain = $this->authenticatedDomain((string) $message->raw_mime, $email);
        if ($domain === null) {
            return null;
        }

        // Only the exact domain that passed DMARC: a parent such as github.io or myshopify.com
        // belongs to someone else, so a tenant subdomain must not borrow its logo.
        return in_array($domain, self::FREE_MAIL, true)
            ? ['b:'.$domain, 'g:'.hash('sha256', $email)]
            : ['b:'.$domain, 'g:'.hash('sha256', $email), 'w:'.$domain];
    }

    /** @return array{mime: string, data: string}|null */
    private function lookup(string $key): ?array
    {
        $value = substr($key, 2);

        return match ($key[0]) {
            'b' => $this->bimi($value),
            'g' => $this->gravatar($value),
            default => $this->websiteIcon($value),
        };
    }

    /**
     * The From domain when the receiving server's own result says DMARC passed for it.
     * The receiver prepends one block: its Received line, its ARC-Seal, its ARC and plain
     * Authentication-Results, then its X-CF lines. Both results must pass and must come
     * before the first X-CF line, which a sender's own headers can only follow.
     */
    public function authenticatedDomain(string $raw, string $fromEmail): ?string
    {
        $domain = strtolower((string) substr(strrchr($fromEmail, '@') ?: '', 1));
        if ($domain === '' || ! preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
            return null;
        }
        $head = preg_split("/\r?\n\r?\n/", $raw, 2)[0] ?? '';
        $lines = preg_split("/\r?\n/", (string) preg_replace("/\r?\n[ \t]+/", ' ', $head)) ?: [];
        $receivers = array_values(array_map('strtolower', (array) config('webmail.trusted_receivers', ['cloudflare-email.net'])));
        $trusted = array_values(array_map('strtolower', (array) config('webmail.trusted_authserv_ids', ['mx.cloudflare.net'])));
        if (! preg_match('/^received:.*?\sby\s+([a-z0-9.-]+)/i', $lines[0], $by) || ! in_array(strtolower($by[1]), $receivers, true)) {
            return null;
        }
        $sealed = $arcPass = $resultPass = null;
        foreach (array_slice($lines, 1) as $line) {
            if (! preg_match('/^([a-z0-9-]+):\s*(.*)$/i', $line, $header)) {
                return null;
            }
            [$name, $value] = [strtolower($header[1]), $header[2]];
            if ($name === 'arc-seal') {
                $sealed ??= preg_match('/(?:^|;)\s*d=([a-z0-9.-]+)/i', $value, $d) === 1 && in_array(strtolower($d[1]), $receivers, true);
            } elseif ($name === 'arc-authentication-results') {
                $arcPass ??= $this->dmarcPassFor($value, $trusted, $domain);
            } elseif ($name === 'authentication-results') {
                $resultPass ??= $this->dmarcPassFor($value, $trusted, $domain);
            } elseif (str_starts_with($name, 'x-cf-')) {
                // The receiver's closing line: decide on what it wrote above.
                return $sealed && $arcPass && $resultPass ? $domain : null;
            } elseif (! in_array($name, ['arc-message-signature', 'received-spf'], true)) {
                return null;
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
        foreach ($this->dns->txt('default._bimi.'.$domain) as $record) {
            if (! preg_match('/^\s*v=BIMI1\s*;/i', $record) || ! preg_match('/(?:^|;)\s*l=([^;\s]+)/i', $record, $location)) {
                continue;
            }
            $svg = $this->fetchPublic($location[1], self::MAX_SVG_BYTES)['body'] ?? null;

            return $svg !== null && $this->safeSvg($svg) ? ['mime' => 'image/svg+xml', 'data' => $svg] : null;
        }

        return null;
    }

    /** @return array{mime: string, data: string}|null */
    private function gravatar(string $hash): ?array
    {
        $response = Http::timeout(4)->connectTimeout(3)->withoutRedirecting()->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions(['decode_content' => false])->get('https://gravatar.com/avatar/'.$hash, ['s' => 96, 'd' => '404']);

        return $response->ok() && $response->header('Content-Encoding') === '' && strlen($response->body()) <= self::MAX_IMAGE_BYTES
            ? $this->image($response->body(), 1) : null;
    }

    /**
     * The largest icon the site declares, else its conventional icon paths.
     *
     * @return array{mime: string, data: string}|null
     */
    private function websiteIcon(string $site): ?array
    {
        $page = $this->fetchPublic('https://'.$site.'/', self::MAX_PAGE_BYTES, 3);
        $base = $page['url'] ?? 'https://'.$site.'/';
        $declared = [];
        $head = $page ? (string) strstr($page['body'].'</head>', '</head>', true) : '';
        preg_match_all('/<link\b[^>]*>/i', $head, $links);
        foreach ($links[0] as $link) {
            $rel = strtolower(preg_match('/\brel\s*=\s*["\']?([^"\'>]+)/i', $link, $m) ? $m[1] : '');
            $href = preg_match('/\bhref\s*=\s*["\']?([^"\'\s>]+)/i', $link, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5) : '';
            if ($href === '' || str_starts_with($href, 'data:') || ! preg_match('/(^|\s)(apple-touch-icon|icon)(\s|$)/', $rel)) {
                continue;
            }
            $side = preg_match_all('/(\d+)x\d+/i', preg_match('/\bsizes\s*=\s*["\']?([^"\'>]+)/i', $link, $m) ? $m[1] : '', $sizes) ? max(array_map('intval', $sizes[1])) : 0;
            $score = (str_contains($rel, 'apple-touch-icon') ? 1000 : 0) + ($side ?: 16);
            if (($url = $this->absolute($base, $href)) !== null) {
                $declared[$url] = max($declared[$url] ?? 0, $score);
            }
        }
        arsort($declared);
        $candidates = array_unique([...array_keys($declared), 'https://'.$site.'/apple-touch-icon.png', 'https://'.$site.'/favicon.ico']);
        foreach (array_slice($candidates, 0, 3) as $url) {
            $icon = $this->fetchPublic($url, self::MAX_ICON_BYTES, 1);
            $image = $icon ? $this->image($icon['body'], self::MIN_ICON_SIDE) : null;
            if ($image) {
                return $image;
            }
        }

        return null;
    }

    /** @return array{mime: string, data: string}|null */
    private function image(string $bytes, int $minSide): ?array
    {
        if ($this->safeSvg($bytes)) {
            return ['mime' => 'image/svg+xml', 'data' => $bytes];
        }
        $info = @getimagesizefromstring($bytes);
        $type = $info[2] ?? null;

        return $info && isset(self::IMAGE_TYPES[$type]) && min($info[0], $info[1]) >= $minSide
            ? ['mime' => self::IMAGE_TYPES[$type], 'data' => $bytes] : null;
    }

    /** Resolves an icon or redirect target against the page it came from; HTTPS only. */
    private function absolute(string $base, string $href): ?string
    {
        if (str_starts_with($href, '//')) {
            $href = 'https:'.$href;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
            return str_starts_with(strtolower($href), 'https://') ? $href : null;
        }
        $parts = parse_url($base);
        $origin = 'https://'.($parts['host'] ?? '');
        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }
        $path = (string) ($parts['path'] ?? '/');

        return $origin.substr($path, 0, (int) strrpos($path, '/') + 1).$href;
    }

    /**
     * HTTPS only, public addresses only, pinned to the checked address, bounded size.
     * Each redirect is checked the same way as the first request.
     *
     * @return array{body: string, url: string}|null
     */
    private function fetchPublic(string $url, int $maxBytes, int $redirects = 0): ?array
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
        // Compressed bodies are refused, so the size cap measures exactly what is held in memory.
        $response = Http::timeout(4)->connectTimeout(3)->withoutRedirecting()->withHeaders(['Accept-Encoding' => 'identity'])->withOptions([
            'decode_content' => false,
            'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$pinned]],
            'progress' => function (int $total, int $downloaded) use ($maxBytes) {
                if ($total > $maxBytes || $downloaded > $maxBytes) {
                    throw new \RuntimeException('Sender photo is larger than allowed.');
                }
            },
        ])->get($url);
        $location = $response->header('Location');
        if ($response->redirect() && $location !== '' && $redirects > 0) {
            $next = $this->absolute($url, $location);

            return $next === null ? null : $this->fetchPublic($next, $maxBytes, $redirects - 1);
        }

        $encoding = strtolower(trim($response->header('Content-Encoding')));
        if (! $response->ok() || ! in_array($encoding, ['', 'identity'], true)) {
            return null;
        }

        return strlen($response->body()) <= $maxBytes ? ['body' => $response->body(), 'url' => $url] : null;
    }

    /** BIMI logos are SVG Tiny PS: no scripts, no external references, no entity tricks. */
    public function safeSvg(string $svg): bool
    {
        return strlen($svg) <= self::MAX_SVG_BYTES
            && preg_match('/<svg[\s>]/i', $svg) === 1
            && preg_match('/<script|<foreignobject|<!entity|<!doctype|javascript:|@import|\son[a-z]+\s*=|(?:xlink:)?href\s*=\s*["\']\s*(?!#)|url\(\s*["\']?\s*(?!#)/i', $svg) === 0;
    }
}
