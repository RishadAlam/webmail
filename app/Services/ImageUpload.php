<?php

namespace App\Services;

use Closure;
use Illuminate\Validation\ValidationException;

class ImageUpload
{
    private const TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    /**
     * Accept a JPEG, PNG or WebP whose size passes $fits, re-encoded when GD is present.
     *
     * @param  Closure(int, int): bool  $fits
     * @return array{0: string, 1: string}
     */
    public function checked(string $bytes, string $field, int $maxBytes, Closure $fits, string $sizeMessage): array
    {
        $info = @getimagesizefromstring($bytes);
        $type = $info[2] ?? null;
        if (! $info || ! isset(self::TYPES[$type])) {
            throw ValidationException::withMessages([$field => 'Choose a JPEG, PNG or WebP photo.']);
        }
        if (! $fits($info[0], $info[1])) {
            throw ValidationException::withMessages([$field => $sizeMessage]);
        }
        // When GD is present the image is re-encoded, which also drops any metadata the browser left in.
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                throw ValidationException::withMessages([$field => 'This photo could not be read. Try another file.']);
            }
            ob_start();
            imagejpeg($image, null, 86);
            $bytes = (string) ob_get_clean();
            imagedestroy($image);
            $type = IMAGETYPE_JPEG;
        }
        if (strlen($bytes) > $maxBytes) {
            throw ValidationException::withMessages([$field => 'This photo is too large. Try a simpler photo.']);
        }

        return [$bytes, self::TYPES[$type]];
    }
}
