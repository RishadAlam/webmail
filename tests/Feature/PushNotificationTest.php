<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\PushSubscription;
use App\Models\RememberedAccount;
use App\Models\User;
use App\Providers\Mail\FakeIngressGateway;
use App\Providers\Mail\IngressGateway;
use App\Services\ImportService;
use App\Services\SignedInAccounts;
use App\Services\WebPushNotifier;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/fictional-device';

    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'webmail.test']);
    }

    /** @return array{p256dh:string, auth:string} */
    private function browserKeys(): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $encode = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['p256dh' => $encode("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => $encode(random_bytes(16))];
    }

    private function mailbox(User $user, string $email): Mailbox
    {
        $box = Mailbox::create(['name' => 'Fictional mailbox', 'email' => $email]);
        $box->users()->attach($user, ['can_send' => true]);

        return $box;
    }

    private function message(Mailbox $box, array $overrides = []): Message
    {
        return Message::create([...['mailbox_id' => $box->id, 'thread_id' => 'thread-'.uniqid(), 'message_id' => '<'.uniqid().'@example.net>',
            'from_name' => 'Fictional Sender', 'from_email' => 'sender@example.net', 'to' => [$box->email], 'cc' => [], 'subject' => 'Quarterly plan',
            'body_text' => 'Fictional', 'raw_mime' => 'Subject: Fictional', 'is_read' => false, 'labels' => [], 'logical_bytes' => 10], ...$overrides]);
    }

    /** @param list<Response> $responses */
    private function notifier(array $responses): WebPushNotifier
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        return new WebPushNotifier(new Client(['handler' => $stack, 'http_errors' => false]));
    }

    private function rememberOnDevice(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        RememberedAccount::create(['device_hash' => hash('sha256', $token), 'user_id' => $user->id,
            'password_fingerprint' => hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key')),
            'auth_version' => (int) $user->auth_version, 'mfa_epoch' => null, 'last_used_at' => now(), 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function subscribe(User $user, ?string $device = null): string
    {
        $device ??= $this->rememberOnDevice($user);
        $this->withCredentials()->withCookie(SignedInAccounts::COOKIE, $device)->actingAs($user)
            ->postJson('/push/subscriptions', ['endpoint' => self::ENDPOINT, 'keys' => $this->browserKeys(), 'content_encoding' => 'aes128gcm'])->assertOk();

        return $device;
    }

    public function test_a_device_subscribes_only_with_a_known_push_service(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/push/key')->assertOk()->assertJsonStructure(['public_key']);
        $this->assertSame($this->getJson('/push/key')->json('public_key'), $this->getJson('/push/key')->json('public_key'));

        foreach (['http://fcm.googleapis.com/x', 'https://169.254.169.254/latest', 'https://fcm.googleapis.com.evil.example/x', 'https://user@fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x'] as $endpoint) {
            $this->withCredentials()->withCookie(SignedInAccounts::COOKIE, $this->rememberOnDevice($user))
                ->postJson('/push/subscriptions', ['endpoint' => $endpoint, 'keys' => $this->browserKeys()])->assertStatus(422);
        }
        $this->assertDatabaseCount('push_subscriptions', 0);

        $device = $this->subscribe($user);
        $this->subscribe($user, $device);
        $this->assertDatabaseCount('push_subscriptions', 1);
        $this->assertStringNotContainsString(self::ENDPOINT, (string) PushSubscription::query()->toBase()->value('endpoint'));

        $this->deleteJson('/push/subscriptions', ['endpoint' => self::ENDPOINT])->assertOk();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_new_inbox_mail_names_the_sender_and_subject_for_members_only(): void
    {
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        $this->mailbox($outsider, 'other@webmail.test');
        $this->subscribe($member);
        $this->subscribe($outsider);
        $fresh = $this->message($box, ['from_name' => "Fictional\u{202E} Sender\n", 'subject' => "Quarterly\tplan"]);
        $read = $this->message($box, ['is_read' => true]);
        $spam = $this->message($box, ['folder' => 'spam']);

        $deliveries = app(WebPushNotifier::class)->deliveries([$fresh->id, $read->id, $spam->id]);

        $this->assertCount(1, $deliveries);
        $this->assertSame($member->id, $deliveries[0]['subscription']->user_id);
        $this->assertSame([[
            'title' => 'Fictional Sender', 'body' => "Quarterly plan\nstudio@webmail.test",
            'tag' => 'webmail-message-'.$fresh->id, 'url' => '/notifications/messages/'.$fresh->id,
        ]], $deliveries[0]['payloads']);
    }

    public function test_a_burst_of_mail_becomes_one_summary(): void
    {
        $member = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        $this->subscribe($member);
        $ids = collect(range(1, WebPushNotifier::SUMMARY_AFTER + 1))->map(fn () => $this->message($box)->id)->all();

        $payloads = app(WebPushNotifier::class)->deliveries($ids)[0]['payloads'];

        $this->assertCount(1, $payloads);
        $this->assertSame((WebPushNotifier::SUMMARY_AFTER + 1).' new messages', $payloads[0]['title']);
    }

    public function test_revoked_sign_ins_stop_notifications(): void
    {
        $member = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        $this->subscribe($member);
        $member->forceFill(['auth_version' => $member->auth_version + 1])->save();

        $this->assertSame([], app(WebPushNotifier::class)->deliveries([$this->message($box)->id]));
    }

    public function test_sending_encrypts_to_the_push_service_and_drops_expired_devices(): void
    {
        $member = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        $this->subscribe($member);
        $message = $this->message($box);

        $this->notifier([new Response(201)])->newMail([$message->id]);
        $this->assertCount(1, $this->sent);
        $request = $this->sent[0]['request'];
        $this->assertSame(self::ENDPOINT, (string) $request->getUri());
        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
        $this->assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
        $this->assertStringNotContainsString('Quarterly plan', (string) $request->getBody());
        $this->assertNotNull(PushSubscription::first()->last_sent_at);

        $this->notifier([new Response(410)])->newMail([$message->id]);
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_opening_a_notification_checks_the_current_account(): void
    {
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        $message = $this->message($box);

        $this->actingAs($member)->get('/notifications/messages/'.$message->id)->assertRedirect('/mail/'.$box->id.'/thread/'.$message->thread_id);
        $this->actingAs($outsider)->get('/notifications/messages/'.$message->id)->assertRedirect('/mail');
        $this->actingAs($outsider)->get('/notifications/messages/999999')->assertRedirect('/mail');
    }

    public function test_importing_mail_hands_the_new_messages_to_the_notifier_once(): void
    {
        $member = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        Address::create(['mailbox_id' => $box->id, 'email' => $box->email]);
        $gateway = new FakeIngressGateway;
        $this->app->instance(IngressGateway::class, $gateway);
        $raw = "From: Fictional Sender <sender@example.net>\r\nTo: studio@webmail.test\r\nSubject: Fictional subject\r\nContent-Type: text/plain\r\n\r\nFictional body";
        $gateway->items = [['id' => 'receipt-one', 'recipient' => $box->email, 'raw' => base64_encode($raw), 'checksum' => hash('sha256', $raw)]];
        $calls = [];
        $this->app->instance(WebPushNotifier::class, new class($calls) extends WebPushNotifier
        {
            public function __construct(private array &$calls) {}

            public function newMail(array $messageIds): void
            {
                $this->calls[] = $messageIds;
            }
        });

        app(ImportService::class)->sync();
        app(ImportService::class)->sync();

        $this->assertSame([[Message::where('mailbox_id', $box->id)->value('id')]], $calls);
    }

    public function test_a_device_must_keep_the_account_signed_in_to_subscribe(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/push/subscriptions', ['endpoint' => self::ENDPOINT, 'keys' => $this->browserKeys()])
            ->assertStatus(422)->assertJsonPath('message', 'Notifications need "Stay signed in on this device". Sign out, then sign in with it ticked.');
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_signing_out_or_removing_the_account_ends_notifications_on_the_server(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $box = $this->mailbox($first, 'studio@webmail.test');
        $box->users()->attach($second, ['can_send' => true]);
        $device = $this->subscribe($first);
        RememberedAccount::create([...RememberedAccount::first()->only(['device_hash', 'password_fingerprint', 'last_used_at', 'expires_at']),
            'user_id' => $second->id, 'auth_version' => (int) $second->auth_version, 'mfa_epoch' => null,
            'password_fingerprint' => hash_hmac('sha256', (string) $second->getAuthPassword(), (string) config('app.key'))]);
        $this->subscribe($second, $device);
        $this->assertCount(2, app(WebPushNotifier::class)->deliveries([$this->message($box)->id]));

        $this->withCookie(SignedInAccounts::COOKIE, $device)->actingAs($first)->post('/accounts/'.$first->id.'/forget');
        $this->assertSame([$second->id], PushSubscription::pluck('user_id')->all());

        $this->withCookie(SignedInAccounts::COOKIE, $device)->actingAs($second)->post('/logout');
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_a_device_no_longer_signed_in_is_dropped_at_send_time(): void
    {
        $member = User::factory()->create();
        $box = $this->mailbox($member, 'studio@webmail.test');
        $this->subscribe($member);
        RememberedAccount::query()->delete();

        $this->assertSame([], app(WebPushNotifier::class)->deliveries([$this->message($box)->id]));
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_a_test_notification_reports_what_the_push_service_answered(): void
    {
        $user = User::factory()->create();
        $device = $this->subscribe($user);
        $this->app->instance(WebPushNotifier::class, $this->notifier([
            new Response(201),
            new Response(403, [], 'the key used to sign '.self::ENDPOINT.' does not match'),
        ]));
        $request = fn () => $this->withCredentials()->withCookie(SignedInAccounts::COOKIE, $device)->actingAs($user)
            ->postJson('/push/test', ['endpoint' => self::ENDPOINT]);

        $request()->assertOk()->assertExactJson(['sent' => true]);
        $this->assertNotNull(PushSubscription::first()->last_sent_at);

        $refused = $request()->assertStatus(422)->json('message');
        $this->assertStringContainsString('refused the notification: 403', $refused);
        $this->assertStringNotContainsString('fictional-device', $refused);
        $this->assertSame(1, PushSubscription::first()->failures);
        $this->assertCount(2, $this->sent);
    }

    public function test_a_test_notification_explains_an_unlinked_browser(): void
    {
        $user = User::factory()->create();
        $this->app->instance(WebPushNotifier::class, $this->notifier([]));

        $this->actingAs($user)->postJson('/push/test', ['endpoint' => self::ENDPOINT])
            ->assertStatus(422)->assertJsonPath('message', 'This browser is not linked to this account for notifications. Turn New mail notifications off and on again.');
        $this->assertCount(0, $this->sent);
    }
}
