<?php

namespace App\Http\Controllers\Push;

use App\Http\Controllers\Controller;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\PushSubscription;
use App\Services\SignedInAccounts;
use App\Services\TrustedDevices;
use App\Services\WebPushNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PushSubscriptionController extends Controller
{
    public const PER_USER = 10;

    public function key(WebPushNotifier $push): JsonResponse
    {
        return response()->json(['public_key' => $push->publicKey()]);
    }

    public function store(Request $request, SignedInAccounts $accounts): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => 'required|string|max:1000',
            'keys.p256dh' => ['required', 'string', 'max:128', 'regex:/\A[A-Za-z0-9_-]+={0,2}\z/'],
            'keys.auth' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9_-]+={0,2}\z/'],
            'content_encoding' => 'sometimes|in:aes128gcm,aesgcm',
        ]);
        abort_unless(WebPushNotifier::allowedEndpoint($data['endpoint']), 422, 'This browser uses a push service WebMail does not support.');
        $user = $request->user();
        $device = $accounts->rememberedDeviceHash($user);
        abort_if($device === null, 422, 'Notifications need "Stay signed in on this device". Sign out, then sign in with it ticked.');
        PushSubscription::updateOrCreate(
            ['user_id' => $user->id, 'endpoint_hash' => hash('sha256', $data['endpoint'])],
            ['device_hash' => $device, 'endpoint' => $data['endpoint'], 'public_key' => $data['keys']['p256dh'], 'auth_token' => $data['keys']['auth'],
                'content_encoding' => $data['content_encoding'] ?? 'aes128gcm', 'auth_version' => (int) $user->auth_version,
                'label' => app(TrustedDevices::class)->label((string) $request->userAgent()), 'failures' => 0],
        );
        $keep = PushSubscription::where('user_id', $user->id)->latest('updated_at')->latest('id')->limit(self::PER_USER)->pluck('id');
        PushSubscription::where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, WebPushNotifier $push): JsonResponse
    {
        $endpoint = $request->validate(['endpoint' => 'required|string|max:1000'])['endpoint'];
        $result = $push->test($request->user(), $endpoint);

        return $result['ok'] ? response()->json(['sent' => true]) : response()->json(['message' => $result['detail']], 422);
    }

    public function destroy(Request $request): JsonResponse
    {
        $endpoint = $request->validate(['endpoint' => 'required|string|max:1000'])['endpoint'];
        PushSubscription::where('user_id', $request->user()->id)->where('endpoint_hash', hash('sha256', $endpoint))->delete();

        return response()->json(['ok' => true]);
    }

    public function open(Request $request, int $message): RedirectResponse
    {
        $found = Message::find($message);
        $mailbox = $found ? Mailbox::find($found->mailbox_id) : null;
        if ($found === null || $mailbox === null || ! $request->user()->can('view', $mailbox)) {
            Inertia::flash('toast', ['type' => 'info', 'message' => 'That message is in another account. Switch accounts to open it.']);

            return redirect('/mail');
        }

        return redirect('/mail/'.$mailbox->id.'/thread/'.rawurlencode((string) $found->thread_id));
    }
}
