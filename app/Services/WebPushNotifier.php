<?php

namespace App\Services;

use App\Models\Message;
use App\Models\PushSubscription;
use App\Models\RememberedAccount;
use App\Models\User;
use GuzzleHttp\Client;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;

class WebPushNotifier
{
    /** Browser push services; the server POSTs to subscription endpoints, so nothing else is accepted. */
    public const HOSTS = ['fcm.googleapis.com', 'push.services.mozilla.com', 'notify.windows.com', 'push.apple.com'];

    public const SUMMARY_AFTER = 3;

    public const MAX_FAILURES = 5;

    public function __construct(private ?ClientInterface $http = null) {}

    public static function allowedEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443) || ! is_string($parts['host'] ?? null)) {
            return false;
        }
        $host = strtolower($parts['host']);

        return collect(self::HOSTS)->contains(fn ($allowed) => $host === $allowed || str_ends_with($host, '.'.$allowed));
    }

    public function publicKey(): string
    {
        return $this->keys()['publicKey'];
    }

    /** @param list<int> $messageIds */
    public function newMail(array $messageIds): void
    {
        $deliveries = $this->deliveries($messageIds);
        if ($deliveries === []) {
            return;
        }
        $push = $this->pusher();
        foreach ($deliveries as ['subscription' => $subscription, 'payloads' => $payloads]) {
            foreach ($payloads as $payload) {
                if (! $this->send($push, $subscription, $payload)) {
                    break;
                }
            }
        }
    }

    /**
     * @param  list<int>  $messageIds
     * @return list<array{subscription: PushSubscription, payloads: list<array{title:string, body:string, tag:string, url:string}>}>
     */
    public function deliveries(array $messageIds): array
    {
        $messages = Message::whereIn('id', $messageIds)->where('folder', 'inbox')->where('is_read', false)->orderBy('id')->get();
        if ($messages->isEmpty()) {
            return [];
        }
        $mailboxes = DB::table('mailboxes')->whereIn('id', $messages->pluck('mailbox_id')->unique())->pluck('email', 'id');
        $members = DB::table('mailbox_user')->whereIn('mailbox_id', $mailboxes->keys())->get(['mailbox_id', 'user_id']);
        $users = User::whereIn('id', $members->pluck('user_id')->unique())->where('active', true)->get()->keyBy('id');
        $subscriptions = $this->signedInDevices(PushSubscription::whereIn('user_id', $users->keys())->get(), $users)->groupBy('user_id');

        $deliveries = [];
        foreach ($subscriptions as $userId => $userSubscriptions) {
            $boxes = $members->where('user_id', $userId)->pluck('mailbox_id')->all();
            $mine = $messages->whereIn('mailbox_id', $boxes)->values();
            $payloads = $mine->count() > self::SUMMARY_AFTER
                ? [['title' => $mine->count().' new messages', 'body' => $this->clean($mailboxes->only($mine->pluck('mailbox_id')->unique()->all())->implode(', '), 200),
                    'tag' => 'webmail-summary-'.$userId, 'url' => '/mail']]
                : array_values($mine->map(fn (Message $message) => $this->payload($message, (string) $mailboxes[$message->mailbox_id]))->all());
            foreach ($userSubscriptions as $subscription) {
                $deliveries[] = ['subscription' => $subscription, 'payloads' => $payloads];
            }
        }

        return $deliveries;
    }

    /**
     * A device keeps receiving an account's mail only while that account still stays signed in there;
     * signing out, removing the account or a password change ends it on the server, whatever the browser does.
     *
     * @param  Collection<int, PushSubscription>  $subscriptions
     * @param  Collection<int, User>  $users
     * @return Collection<int, PushSubscription>
     */
    private function signedInDevices(Collection $subscriptions, Collection $users): Collection
    {
        $rows = RememberedAccount::whereIn('device_hash', $subscriptions->pluck('device_hash')->unique())
            ->whereIn('user_id', $users->keys())->where('expires_at', '>', now())->get()
            ->keyBy(fn (RememberedAccount $row) => $row->device_hash.'|'.$row->user_id);
        $accounts = app(SignedInAccounts::class);
        [$live, $ended] = $subscriptions->partition(function (PushSubscription $subscription) use ($rows, $users, $accounts) {
            $user = $users[$subscription->user_id];
            $row = $rows[$subscription->device_hash.'|'.$subscription->user_id] ?? null;

            return $subscription->auth_version === (int) $user->auth_version && $row !== null && $accounts->deviceRowValid($user, $row);
        });
        PushSubscription::whereIn('id', $ended->pluck('id'))->delete();

        return $live->values();
    }

    /** @return array{title:string, body:string, tag:string, url:string} */
    private function payload(Message $message, string $mailbox): array
    {
        $subject = $this->clean((string) $message->subject, 140);

        return [
            'title' => $this->clean((string) ($message->from_name ?: $message->from_email), 80) ?: 'New message',
            'body' => ($subject === '' ? '(no subject)' : $subject)."\n".$this->clean($mailbox, 120),
            'tag' => 'webmail-message-'.$message->id,
            'url' => '/notifications/messages/'.$message->id,
        ];
    }

    /**
     * Sends one test notification to this account's subscription for the given browser, through the
     * same checks and push call as new mail, and says what the push service answered.
     *
     * @return array{ok: bool, detail: string}
     */
    public function test(User $user, string $endpoint): array
    {
        $subscription = PushSubscription::where('user_id', $user->id)->where('endpoint_hash', hash('sha256', $endpoint))->first();
        if ($subscription === null) {
            return ['ok' => false, 'detail' => 'This browser is not linked to this account for notifications. Turn New mail notifications off and on again.'];
        }
        if ($this->signedInDevices(collect([$subscription]), collect([$user->id => $user]))->isEmpty()) {
            return ['ok' => false, 'detail' => 'This device no longer counts as signed in to this account, so it gets no notifications. Sign out, sign in with "Stay signed in on this device" ticked, then turn notifications on again.'];
        }

        return $this->deliver($this->pusher(), $subscription, ['title' => 'WebMail test notification', 'body' => 'Notifications work on this device.', 'tag' => 'webmail-test', 'url' => '/mail']);
    }

    private function pusher(): WebPush
    {
        return new WebPush(['VAPID' => ['subject' => $this->subject(), ...$this->keys()]], ['TTL' => 86400, 'urgency' => 'normal'],
            client: $this->http ?? new Client(['timeout' => 5, 'connect_timeout' => 3, 'allow_redirects' => false, 'http_errors' => false]),
            logger: app('log'));
    }

    /** @param array{title:string, body:string, tag:string, url:string} $payload */
    private function send(WebPush $push, PushSubscription $subscription, array $payload): bool
    {
        return $this->deliver($push, $subscription, $payload)['ok'];
    }

    /**
     * @param  array{title:string, body:string, tag:string, url:string}  $payload
     * @return array{ok: bool, detail: string}
     */
    private function deliver(WebPush $push, PushSubscription $subscription, array $payload): array
    {
        try {
            $report = $push->sendOneNotification(Subscription::create([
                'endpoint' => $subscription->endpoint,
                'publicKey' => $subscription->public_key,
                'authToken' => $subscription->auth_token,
                'contentEncoding' => $subscription->content_encoding,
            ]), json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $error) {
            report($error);
            $this->failed($subscription);

            return ['ok' => false, 'detail' => 'The notification could not be sent: '.$this->redact($error->getMessage())];
        }
        if ($report->isSubscriptionExpired()) {
            $subscription->delete();

            return ['ok' => false, 'detail' => 'The push service says this browser subscription has ended. Turn New mail notifications off and on again.'];
        }
        if (! $report->isSuccess()) {
            $status = $report->getResponse()?->getStatusCode();
            $reason = $this->redact(trim(($status !== null ? $status.' ' : '').$report->getReason()));
            Log::warning('Web push refused', ['status' => $status, 'reason' => $reason, 'host' => parse_url($subscription->endpoint, PHP_URL_HOST)]);
            $this->failed($subscription);

            return ['ok' => false, 'detail' => 'The push service refused the notification: '.$reason];
        }
        $subscription->forceFill(['failures' => 0, 'last_sent_at' => now()])->save();

        return ['ok' => true, 'detail' => 'Sent'];
    }

    /** Push errors can quote the subscription URL, which is a per-device secret. */
    private function redact(string $text): string
    {
        return $this->clean((string) preg_replace('~https?://\S+~i', '[push service]', $text), 300);
    }

    private function failed(PushSubscription $subscription): void
    {
        if ($subscription->failures + 1 >= self::MAX_FAILURES) {
            $subscription->delete();

            return;
        }
        $subscription->increment('failures');
    }

    private function clean(string $text, int $limit): string
    {
        return mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text)), 0, $limit);
    }

    private function subject(): string
    {
        $url = (string) config('app.url');

        return str_starts_with($url, 'https://') ? $url : 'mailto:no-reply@'.config('webmail.domain');
    }

    /** @return array{publicKey:string, privateKey:string} */
    private function keys(): array
    {
        $row = DB::table('web_push_keys')->where('id', 1)->first();
        if ($row === null) {
            $keys = VAPID::createVapidKeys();
            DB::table('web_push_keys')->insertOrIgnore(['id' => 1, 'public_key' => $keys['publicKey'],
                'private_key' => Crypt::encryptString($keys['privateKey']), 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('web_push_keys')->where('id', 1)->first();
        }

        return ['publicKey' => (string) $row->public_key, 'privateKey' => Crypt::decryptString((string) $row->private_key)];
    }
}
