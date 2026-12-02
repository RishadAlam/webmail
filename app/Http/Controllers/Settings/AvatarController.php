<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserAvatar;
use App\Services\ImageUpload;
use App\Services\SignedInAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class AvatarController extends Controller
{
    public const SIZE = 256;

    public const MAX_BYTES = 65536;

    public function show(Request $request, User $user, SignedInAccounts $accounts): Response
    {
        $visible = $request->user()->id === $user->id || $accounts->usable($user->id) !== null;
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

    public function store(Request $request, ImageUpload $images): JsonResponse
    {
        $request->validate(['photo' => ['required', 'file', 'max:'.(int) (self::MAX_BYTES / 1024)]]);
        $bytes = (string) file_get_contents($request->file('photo')->getRealPath());
        [$bytes, $mime] = $images->checked($bytes, 'photo', self::MAX_BYTES,
            fn (int $width, int $height) => $width === self::SIZE && $height === self::SIZE,
            'Crop the photo before saving it.');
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
}
