<?php

namespace App\Support;

// The MIME parser returns IDs without angle brackets while sent mail and provider events keep them, so compare in one form.
final class MessageId
{
    public static function normalize(?string $id): ?string
    {
        $id = trim(trim((string) $id), '<>');

        return $id === '' || strlen($id) > 990 || preg_match('/[\s<>]/', $id) ? null : '<'.$id.'>';
    }

    /** @return list<string> */
    public static function variants(string $id): array
    {
        $normalized = self::normalize($id);

        return $normalized === null ? [] : [$normalized, trim($normalized, '<>')];
    }
}
