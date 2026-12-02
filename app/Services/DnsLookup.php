<?php

namespace App\Services;

/** Thin wrapper over PHP's resolver so lookups can be replaced in tests. */
class DnsLookup
{
    /** @return list<string> */
    public function txt(string $name): array
    {
        $records = @dns_get_record($name, DNS_TXT) ?: [];

        return array_map(fn (array $record) => (string) ($record['txt'] ?? implode('', $record['entries'] ?? [])), $records);
    }

    /** @return list<string> */
    public function addresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $record) => (string) ($record['ip'] ?? $record['ipv6'] ?? ''), $records)));
    }
}
