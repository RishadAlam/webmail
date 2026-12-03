<?php

namespace Tests\Feature;

use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use App\Services\DnsLookup;
use App\Services\SenderPhotos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SenderPhotoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Mailbox $box;

    /** @var array<string, list<string>> */
    private array $txt = [];

    /** @var array<string, list<string>> */
    private array $hosts = [];

    private const LOGO = '<svg xmlns="http://www.w3.org/2000/svg" version="1.2" baseProfile="tiny-ps" viewBox="0 0 10 10"><title>Lantern</title><rect width="10" height="10" fill="#e37400"/></svg>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->box = Mailbox::create(['name' => 'Fictional studio', 'email' => 'studio@example.test']);
        $this->box->users()->attach($this->user, ['can_send' => true]);
        $this->actingAs($this->user);
        $test = $this;
        $this->app->instance(DnsLookup::class, new class($test) extends DnsLookup
        {
            public function __construct(private SenderPhotoTest $test) {}

            public function txt(string $name): array
            {
                return $this->test->txtFor($name);
            }

            public function addresses(string $host): array
            {
                return $this->test->addressesFor($host);
            }
        });
    }

    /** @return list<string> */
    public function txtFor(string $name): array
    {
        return $this->txt[$name] ?? [];
    }

    /** @return list<string> */
    public function addressesFor(string $host): array
    {
        return $this->hosts[$host] ?? [];
    }

    private const CLOUDFLARE_RECEIVED = "Received: from mail.example.net (2001:db8::1) by cloudflare-email.net (cloudflare) id Ab12 for <studio@example.test>; Wed, 02 Dec 2026 09:37:39 +0000\r\n";

    /** Laid out like real Cloudflare Email Routing mail: its Received line, its block, then the sender's own headers. */
    private function message(string $from, string $cloudflareBlock, string $senderHeaders = '', string $firstReceived = self::CLOUDFLARE_RECEIVED): Message
    {
        $raw = $firstReceived.$cloudflareBlock."Received: by mail.example.net with SMTP id 1\r\n".$senderHeaders
            ."From: Sender <$from>\r\nTo: studio@example.test\r\nSubject: Fictional\r\n\r\nHello.";

        return Message::create(['mailbox_id' => $this->box->id, 'thread_id' => (string) Str::uuid(), 'message_id' => '<'.Str::uuid().'@example.net>',
            'from_name' => 'Sender', 'from_email' => $from, 'to' => ['studio@example.test'], 'cc' => [], 'subject' => 'Fictional',
            'body_text' => 'Hello.', 'raw_mime' => $raw, 'folder' => 'inbox', 'is_read' => false, 'logical_bytes' => strlen($raw)]);
    }

    private function passed(string $domain): string
    {
        return "ARC-Seal: i=2; a=rsa-sha256; s=cf2024-1; d=cloudflare-email.net; cv=pass\r\n"
            ."ARC-Authentication-Results: i=2; mx.cloudflare.net; dkim=pass header.d=$domain; dmarc=pass header.from=$domain policy.dmarc=none\r\n"
            ."Received-SPF: none (mx.cloudflare.net: no SPF records found)\r\n"
            ."Authentication-Results: mx.cloudflare.net;\r\n\tdkim=pass header.d=$domain; dmarc=pass header.from=$domain policy.dmarc=none; spf=none\r\n"
            ."X-CF-SpamH-Score: 1\r\n";
    }

    public function test_a_bimi_logo_is_served_for_mail_that_passed_dmarc_and_cached(): void
    {
        $this->txt['default._bimi.lantern.example'] = ['v=BIMI1; l=https://logos.lantern.example/bimi.svg; a='];
        $this->hosts['logos.lantern.example'] = ['93.184.216.34'];
        Http::fake(['logos.lantern.example/*' => Http::response(self::LOGO, 200, ['Content-Type' => 'image/svg+xml'])]);
        $message = $this->message('news@lantern.example', $this->passed('lantern.example'));

        // Opening mail only reads the cache, so the sender cannot learn when it was read.
        $this->get('/messages/'.$message->id.'/sender-photo')->assertNotFound();
        Http::assertNothingSent();

        $this->assertSame(1, app(SenderPhotos::class)->prefetch());
        $this->assertSame(0, app(SenderPhotos::class)->prefetch());
        $this->get('/messages/'.$message->id.'/sender-photo')->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        $this->get('/messages/'.$message->id.'/sender-photo')->assertOk();
        Http::assertSentCount(1);
    }

    public function test_a_gravatar_is_used_when_the_domain_has_no_logo(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYPj/HwADAgH/eL9GtQAAAABJRU5ErkJggg==', true);
        Http::fake(['gravatar.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);
        $message = $this->message('noor@people.example', $this->passed('people.example'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$message->id.'/sender-photo')->assertOk()->assertHeader('Content-Type', 'image/png');
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://gravatar.com/avatar/'.hash('sha256', 'noor@people.example')));
    }

    public function test_unauthenticated_or_spoofed_mail_never_gets_a_photo(): void
    {
        Http::fake();
        $this->txt['default._bimi.bank.example'] = ['v=BIMI1; l=https://logos.bank.example/bimi.svg'];
        $this->hosts['logos.bank.example'] = ['93.184.216.34'];

        $failedBlock = str_replace('dmarc=pass', 'dmarc=fail', $this->passed('bank.example'));
        $plain = $this->message('alerts@bank.example', "Received-SPF: none\r\n");
        $injected = $this->message('alerts@bank.example', "Received-SPF: none\r\n", $this->passed('bank.example'));
        $appendedAfterFail = $this->message('alerts@bank.example', $failedBlock.$this->passed('bank.example'));
        $otherServer = $this->message('alerts@bank.example', str_replace('mx.cloudflare.net', 'mx.attacker.example', $this->passed('bank.example')));
        $otherDomain = $this->message('alerts@bank.example', $this->passed('attacker.example'));
        $failed = $this->message('alerts@bank.example', $failedBlock);
        $relayFirst = $this->message('alerts@bank.example', $this->passed('bank.example'), '', "Received: from a by relay.attacker.example with SMTP\r\n");
        // Cloudflare's block without its own result, then a forged one written directly after it.
        $withoutResult = $this->message('alerts@bank.example', preg_replace('/Authentication-Results: mx[^\n]*\n\t[^\n]*\n/', '', $this->passed('bank.example'))
            ."Authentication-Results: mx.cloudflare.net; dmarc=pass header.from=bank.example\r\nX-CF-SpamH-Score: 0\r\n");
        $foreignSeal = $this->message('alerts@bank.example', str_replace('d=cloudflare-email.net', 'd=attacker.example', $this->passed('bank.example')));
        $secondBy = $this->message('alerts@bank.example', $this->passed('bank.example'), '', "Received: from a by relay.attacker.example id x by cloudflare-email.net (cloudflare)\r\n");
        app(SenderPhotos::class)->prefetch();

        foreach ([$plain, $injected, $appendedAfterFail, $withoutResult, $foreignSeal, $otherServer, $otherDomain, $failed, $relayFirst, $secondBy] as $message) {
            $this->get('/messages/'.$message->id.'/sender-photo')->assertNotFound();
        }
        Http::assertNothingSent();
    }

    public function test_logos_from_private_addresses_or_with_active_content_are_refused(): void
    {
        $this->txt['default._bimi.inside.example'] = ['v=BIMI1; l=https://logos.inside.example/bimi.svg'];
        $this->hosts['logos.inside.example'] = ['10.0.0.5'];
        $this->txt['default._bimi.script.example'] = ['v=BIMI1; l=https://logos.script.example/bimi.svg'];
        $this->hosts['logos.script.example'] = ['93.184.216.34'];
        Http::fake([
            'logos.script.example/*' => Http::response('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'gravatar.com/*' => Http::response('', 404),
        ]);

        $inside = $this->message('a@inside.example', $this->passed('inside.example'));
        $script = $this->message('a@script.example', $this->passed('script.example'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$inside->id.'/sender-photo')->assertNotFound();
        $this->get('/messages/'.$script->id.'/sender-photo')->assertNotFound();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'logos.inside.example'));
    }

    private const ICON_40 = 'iVBORw0KGgoAAAANSUhEUgAAACgAAAAoAQMAAAC2MCouAAAAA1BMVEUeeMjDmwrcAAAADElEQVQI12NgGFkAAADwAAHXt5aiAAAAAElFTkSuQmCC';

    private const ICON_16 = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQAQMAAAAlPW0iAAAAA1BMVEUeeMjDmwrcAAAADElEQVQI12NgIA0AAAAwAAHHqoWOAAAAAElFTkSuQmCC';

    public function test_a_company_website_icon_is_used_after_bimi_and_gravatar_following_checked_redirects(): void
    {
        $this->hosts['shop.example'] = ['93.184.216.34'];
        $this->hosts['www.shop.example'] = ['93.184.216.35'];
        Http::fake([
            'gravatar.com/*' => Http::response('', 404),
            'https://shop.example/' => Http::response('', 301, ['Location' => 'https://www.shop.example/']),
            'https://www.shop.example/' => Http::response('<html><head><link rel="icon" href="/tiny.png" sizes="16x16">'
                .'<link rel="apple-touch-icon" href="/apple-icon?v=1&amp;x=2" sizes="180x180"></head><body>Shop</body></html>'),
            'https://www.shop.example/apple-icon*' => Http::response(base64_decode(self::ICON_40, true), 200, ['Content-Type' => 'image/png']),
        ]);
        $message = $this->message('news@shop.example', $this->passed('shop.example'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$message->id.'/sender-photo')->assertOk()->assertHeader('Content-Type', 'image/png');
        Http::assertSent(fn ($request) => $request->url() === 'https://www.shop.example/apple-icon?v=1&x=2');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'tiny.png'));
    }

    public function test_free_mail_senders_never_get_their_provider_website_icon(): void
    {
        $this->hosts['gmail.com'] = ['93.184.216.34'];
        Http::fake(['gravatar.com/*' => Http::response('', 404)]);
        $message = $this->message('friend@gmail.com', $this->passed('gmail.com'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$message->id.'/sender-photo')->assertNotFound();
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://gmail.com/'));
    }

    public function test_website_icons_refuse_private_redirects_and_tiny_images(): void
    {
        $this->hosts['redirect.example'] = ['93.184.216.34'];
        $this->hosts['intranet.redirect.example'] = ['192.168.1.10'];
        $this->hosts['tiny.example'] = ['93.184.216.36'];
        Http::fake([
            'gravatar.com/*' => Http::response('', 404),
            'https://redirect.example/*' => Http::response('', 302, ['Location' => 'https://intranet.redirect.example/']),
            'https://tiny.example/' => Http::response('<head><link rel="icon" href="/favicon.png"></head>'),
            'https://tiny.example/*' => Http::response(base64_decode(self::ICON_16, true), 200, ['Content-Type' => 'image/png']),
        ]);
        $redirected = $this->message('a@redirect.example', $this->passed('redirect.example'));
        $tiny = $this->message('a@tiny.example', $this->passed('tiny.example'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$redirected->id.'/sender-photo')->assertNotFound();
        $this->get('/messages/'.$tiny->id.'/sender-photo')->assertNotFound();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'intranet.redirect.example'));
    }

    public function test_a_tenant_subdomain_never_borrows_its_platform_logo_or_icon(): void
    {
        $this->txt['default._bimi.platform.example'] = ['v=BIMI1; l=https://logos.platform.example/bimi.svg'];
        $this->hosts['logos.platform.example'] = ['93.184.216.34'];
        $this->hosts['platform.example'] = ['93.184.216.34'];
        Http::fake(['gravatar.com/*' => Http::response('', 404)]);
        $message = $this->message('shop@tenant.platform.example', $this->passed('tenant.platform.example'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$message->id.'/sender-photo')->assertNotFound();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '://platform.example') || str_contains($request->url(), 'logos.platform.example'));
    }

    public function test_compressed_responses_are_refused_so_the_size_cap_holds(): void
    {
        $this->hosts['zip.example'] = ['93.184.216.34'];
        Http::fake([
            'gravatar.com/*' => Http::response('', 404),
            'https://zip.example/*' => Http::response(base64_decode(self::ICON_40, true), 200, ['Content-Type' => 'image/png', 'Content-Encoding' => 'gzip']),
        ]);
        $message = $this->message('a@zip.example', $this->passed('zip.example'));
        app(SenderPhotos::class)->prefetch();

        $this->get('/messages/'.$message->id.'/sender-photo')->assertNotFound();
        Http::assertSent(fn ($request) => $request->hasHeader('Accept-Encoding', 'identity') && str_contains($request->url(), 'zip.example'));
    }

    public function test_only_people_with_access_to_the_mailbox_can_load_a_sender_photo(): void
    {
        Http::fake();
        $message = $this->message('news@lantern.example', $this->passed('lantern.example'));

        $this->actingAs(User::factory()->create())->get('/messages/'.$message->id.'/sender-photo')->assertForbidden();
        Http::assertNothingSent();
    }
}
