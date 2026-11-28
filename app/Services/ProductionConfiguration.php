<?php

namespace App\Services;

use Illuminate\Encryption\Encrypter;
use Illuminate\Support\ConfigurationUrlParser;
use Pdo\Mysql;

class ProductionConfiguration
{
    private const DURABLE_DRIVERS = ['mysql', 'mariadb', 'pgsql'];

    /** @return list<string> */
    public function errors(): array
    {
        $errors = [];
        if (config('app.debug') !== false) {
            $errors[] = 'APP_DEBUG must be false.';
        }
        if (! $this->isDurable((string) config('database.default'))) {
            $errors[] = 'DB_CONNECTION and its URL must use durable MySQL/MariaDB (mysql, mariadb) or PostgreSQL (pgsql).';
        }
        if (! $this->protectedTransport((string) config('database.default'))) {
            $errors[] = 'The database must be on this server (localhost, 127.0.0.1, ::1 or a socket) or use verified TLS: MYSQL_ATTR_SSL_CA for MySQL, sslmode=verify-full for PostgreSQL, including any DB_URL override.';
        }
        $sessionConnection = (string) (config('session.connection') ?: config('database.default'));
        if (config('session.driver') !== 'database' || ! $this->isDurable($sessionConnection) || ! $this->protectedTransport($sessionConnection)) {
            $errors[] = 'Sessions must use the database driver with a durable, protected database connection.';
        }
        if (config('session.encrypt') !== true || config('session.secure') !== true || config('session.http_only') !== true) {
            $errors[] = 'SESSION_ENCRYPT, SESSION_SECURE_COOKIE and SESSION_HTTP_ONLY must be true.';
        }
        if (! in_array(config('session.same_site'), ['lax', 'strict'], true) || config('session.domain')) {
            $errors[] = 'Sessions require SameSite lax/strict and a host-only cookie (no SESSION_DOMAIN).';
        }
        $url = parse_url((string) config('app.url'));
        if (! is_array($url) || ($url['scheme'] ?? null) !== 'https' || empty($url['host']) || ! in_array($url['path'] ?? '', ['', '/'], true) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            $errors[] = 'APP_URL must be an HTTPS origin without credentials, path, query or fragment.';
        }
        if (! $this->publicMailDomain((string) config('webmail.domain'))) {
            $errors[] = 'MAIL_DOMAIN must be an explicit public receiving domain; local, example and reserved domains are forbidden.';
        }
        $key = (string) config('app.key');
        $decoded = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;
        if (! is_string($decoded) || ! Encrypter::supported($decoded, (string) config('app.cipher'))) {
            $errors[] = 'APP_KEY must be a valid encryption key for APP_CIPHER. Preserve the existing key when restoring mail.';
        }
        foreach (config('deployment.trusted_proxies', []) as $proxy) {
            if (! $this->validProxy($proxy)) {
                $errors[] = 'TRUSTED_PROXIES must contain explicit IP addresses or bounded CIDRs; wildcards are forbidden.';
                break;
            }
        }

        return $errors;
    }

    public function assertSafe(): void
    {
        $errors = $this->errors();
        if ($errors !== []) {
            throw new \RuntimeException('Unsafe production configuration: '.implode(' ', $errors));
        }
    }

    private function isDurable(string $connection): bool
    {
        $driver = config("database.connections.$connection.driver");

        return in_array($driver, self::DURABLE_DRIVERS, true)
            && ($this->resolvedConnection($connection)['driver'] ?? null) === $driver;
    }

    private function protectedTransport(string $connection): bool
    {
        $resolved = $this->resolvedConnection($connection);

        return match ($resolved['driver'] ?? null) {
            'pgsql' => ($resolved['sslmode'] ?? null) === 'verify-full',
            'mysql', 'mariadb' => $this->localMysql($resolved) || $this->verifiedMysqlTls($resolved),
            default => false,
        };
    }

    /** @param  array<string, mixed>  $connection */
    private function localMysql(array $connection): bool
    {
        if (is_string($connection['unix_socket'] ?? null) && $connection['unix_socket'] !== '') {
            return true;
        }

        return in_array($connection['host'] ?? null, ['localhost', '127.0.0.1', '::1'], true);
    }

    /** @param  array<string, mixed>  $connection */
    private function verifiedMysqlTls(array $connection): bool
    {
        if (! class_exists(Mysql::class)) {
            return false;
        }
        $options = is_array($connection['options'] ?? null) ? $connection['options'] : [];

        return is_string($options[Mysql::ATTR_SSL_CA] ?? null) && $options[Mysql::ATTR_SSL_CA] !== ''
            && ($options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? null) === true;
    }

    /** @return array<string, mixed> */
    private function resolvedConnection(string $connection): array
    {
        $configuration = config("database.connections.$connection");
        if (! is_array($configuration)) {
            return [];
        }
        try {
            return (new ConfigurationUrlParser)->parseConfiguration($configuration);
        } catch (\InvalidArgumentException) {
            return [];
        }
    }

    private function publicMailDomain(string $domain): bool
    {
        $domain = strtolower($domain);
        if (strlen($domain) > 253 || filter_var($domain, FILTER_VALIDATE_IP)
            || ! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $domain)) {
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

    private function validProxy(mixed $proxy): bool
    {
        if (! is_string($proxy)) {
            return false;
        }
        $parts = explode('/', $proxy);
        if (count($parts) > 2 || ! filter_var($parts[0], FILTER_VALIDATE_IP)) {
            return false;
        }

        return count($parts) === 1 || (ctype_digit($parts[1]) && (int) $parts[1] > 0 && (int) $parts[1] <= (str_contains($parts[0], ':') ? 128 : 32));
    }
}
