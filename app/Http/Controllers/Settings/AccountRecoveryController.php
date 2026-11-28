<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\TrustedDevice;
use App\Services\AccountCodes;
use App\Services\TrustedDevices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AccountRecoveryController extends Controller
{
    public function sendCode(Request $request, AccountCodes $codes): JsonResponse
    {
        $email = mb_strtolower(trim((string) $request->validate(['email' => 'required|email:rfc|max:254'])['email']));
        $domain = mb_strtolower((string) config('webmail.domain'));
        if (str_ends_with($email, '@'.$domain) || $email === mb_strtolower($request->user()->email)) {
            throw ValidationException::withMessages(['email' => "Use an address outside WebMail, such as your Gmail. You can't read WebMail mail while you're locked out."]);
        }
        $result = $codes->issue($request->user(), 'recovery_email', $email, $email);
        abort_if($result === 'wait', 429, 'A code was just sent. Wait a minute before asking for another.');
        abort_if($result === 'unavailable', 503, "The code couldn't be sent right now. Try again later.");

        return response()->json(['message' => 'Code sent to '.$email.'.', 'minutes' => AccountCodes::MINUTES]);
    }

    public function verify(Request $request, AccountCodes $codes): JsonResponse
    {
        $code = trim((string) $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/']])['code']);
        $email = $codes->consume($request->user(), 'recovery_email', $code);
        if (! is_string($email)) {
            throw ValidationException::withMessages(['code' => 'Wrong code. Try again or request a new one.']);
        }
        $request->user()->forceFill(['recovery_email' => $email, 'recovery_email_verified_at' => now()])->save();

        return response()->json(['message' => 'Recovery email added.', 'email' => $email]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->user()->forceFill(['recovery_email' => null, 'recovery_email_verified_at' => null])->save();

        return response()->json(['message' => 'Recovery email removed.']);
    }

    public function forgetDevice(Request $request, TrustedDevice $device): JsonResponse
    {
        abort_unless($device->user_id === $request->user()->id, 404);
        $device->delete();

        return response()->json(['message' => 'Device removed. It will ask for a code next time.']);
    }

    public function forgetDevices(Request $request, TrustedDevices $devices): JsonResponse
    {
        $devices->forget($request->user());

        return response()->json(['message' => 'All devices removed. Each will ask for a code next time.']);
    }
}
