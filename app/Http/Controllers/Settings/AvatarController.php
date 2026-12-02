<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserAvatar;
use App\Services\SignedInAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AvatarController extends Controller
{
    public const SIZE = 256;

    public const MAX_BYTES = 65536;

    private const TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    public function show(Request $request, User $user, SignedInAccounts $accounts): Response
    {
        $visible = $request->user()->id === $user->id || in_array($user->id, array_column($accounts->list(), 'id'), true);
        abort_unless($visible, 404);
        $avatar = UserAvatar::find($user->id);
        if ($avatar === null) {
            abort(404);
        }

        return response(base64_decode($avatar->data, true) ?: '', 200, [
            'Content-Type' => $avatar->mime,
            'Content-Disposition' => 'inline; filename="avatar"',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:'.(int) (self::MAX_BYTES / 1024)]]);
        $bytes = (string) file_get_contents($request->file('photo')->getRealPath());
        [$bytes, $mime] = $this->checked($bytes);
        $user = $request->user();
        DB::transaction(function () use ($user, $bytes, $mime) {
            UserAvatar::updateOrCreate(['user_id' => $user->id], ['mime' => $mime, 'data' => base64_encode($bytes)]);
            $user->forceFill(['avatar_version' => ($user->avatar_version ?? 0) + 1])->save();
        });

        return response()->json(['avatar_url' => $user->fresh()->avatar_url]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        DB::transaction(function () use ($user) {
            UserAvatar::whereKey($user->id)->delete();
            $user->forceFill(['avatar_version' => null])->save();
        });

        return response()->json(['avatar_url' => null]);
    }

    /** @return array{0: string, 1: string} */
    private function checked(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        $type = $info[2] ?? null;
        if (! $info || ! isset(self::TYPES[$type]) || $info[0] !== self::SIZE || $info[1] !== self::SIZE) {
            throw ValidationException::withMessages(['photo' => 'Choose a JPEG, PNG or WebP photo, then crop it before saving.']);
        }
        // When GD is present the image is re-encoded, which also drops any metadata the browser left in.
        if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                throw ValidationException::withMessages(['photo' => 'This photo could not be read. Try another file.']);
            }
            ob_start();
            imagejpeg($image, null, 88);
            $bytes = (string) ob_get_clean();
            imagedestroy($image);
            $type = IMAGETYPE_JPEG;
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['photo' => 'This photo is too large. Try a simpler photo.']);
        }

        return [$bytes, self::TYPES[$type]];
    }
}
