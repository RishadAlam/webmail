<?php

namespace App\Http\Controllers\Settings;

use App\Enums\MailBackground;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserBackground;
use App\Services\ImageUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ThemePhotoController extends Controller
{
    public const MAX_SIDE = 2560;

    public const MIN_SIDE = 320;

    public const MAX_BYTES = 1572864;

    public function show(Request $request, User $user): Response
    {
        abort_unless($request->user()->id === $user->id, 404);
        $background = UserBackground::find($user->id);
        if ($background === null) {
            abort(404);
        }

        return response(base64_decode($background->data, true) ?: '', 200, [
            'Content-Type' => $background->mime,
            'Content-Disposition' => 'inline; filename="theme"',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function store(Request $request, ImageUpload $images): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:'.(int) (self::MAX_BYTES / 1024)]]);
        [$bytes, $mime] = $images->checked((string) file_get_contents($request->file('photo')->getRealPath()), 'photo', self::MAX_BYTES,
            fn (int $width, int $height) => min($width, $height) >= self::MIN_SIDE && max($width, $height) <= self::MAX_SIDE,
            'Choose a photo at least 320 pixels on each side.');
        $user = $request->user();
        DB::transaction(function () use ($user, $bytes, $mime) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            UserBackground::updateOrCreate(['user_id' => $user->id], ['mime' => $mime, 'data' => base64_encode($bytes)]);
            $preferences = $user->preferences ?? [];
            $user->forceFill([
                'background_version' => ($user->background_version ?? 0) + 1,
                'preferences' => [...$preferences, 'background' => MailBackground::Custom->value, '_revision' => (int) ($preferences['_revision'] ?? 0) + 1],
            ])->save();
        });
        $user->refresh();

        return response()->json(['background_url' => $user->background_url, 'preferences' => $user->preferences]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        DB::transaction(function () use ($user) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            UserBackground::whereKey($user->id)->delete();
            $preferences = $user->preferences ?? [];
            if (($preferences['background'] ?? null) === MailBackground::Custom->value) {
                $preferences = [...$preferences, 'background' => MailBackground::None->value, '_revision' => (int) ($preferences['_revision'] ?? 0) + 1];
            }
            $user->forceFill(['background_version' => null, 'preferences' => $preferences])->save();
        });
        $user->refresh();

        return response()->json(['background_url' => null, 'preferences' => $user->preferences]);
    }
}
