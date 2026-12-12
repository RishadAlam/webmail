<?php

namespace Tests\Feature;

use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use App\Services\ConnectionConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MailSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['webmail.provider' => 'resend', 'webmail.worker_url' => null, 'webmail.worker_secret' => null]);
        $this->actingAs(User::factory()->create());
    }

    public function test_refresh_without_a_receiving_connection_explains_the_missing_setup(): void
    {
        Log::spy();

        $this->postJson('/sync')
            ->assertStatus(503)
            ->assertExactJson(['message' => "Receiving isn't connected yet. An administrator can connect it in Administration → Connections."]);

        Log::shouldNotHaveReceived('error');
    }

    public function test_refresh_reports_an_unreachable_worker_without_a_server_error(): void
    {
        config(['webmail.worker_url' => 'https://ingress.fictional-mail.workers.dev', 'webmail.worker_secret' => str_repeat('s', 40)]);
        Http::fake(['https://ingress.fictional-mail.workers.dev/*' => Http::response('', 502)]);
        Log::spy();

        $this->postJson('/sync')
            ->assertStatus(503)
            ->assertExactJson(['message' => 'New mail could not be checked. Try again in a few minutes.']);

        Log::shouldHaveReceived('error')->once();
    }

    public function test_refresh_limit_says_when_to_try_again(): void
    {
        config(['webmail.provider' => 'mock']);
        $this->postJson('/sync')->assertOk();
        $this->postJson('/sync')->assertOk();

        $response = $this->postJson('/sync')->assertStatus(429)->assertHeader('Retry-After');
        $seconds = (int) $response->headers->get('Retry-After');
        $this->assertGreaterThan(0, $seconds);
        $response->assertExactJson(['message' => "Too many requests. Try again in $seconds seconds."]);
    }

    public function test_refresh_with_the_local_simulator_still_reports_a_simulated_check(): void
    {
        config(['webmail.provider' => 'mock']);

        $this->postJson('/sync')->assertOk()->assertJsonPath('simulated', true);
    }

    public function test_worker_wake_is_accepted_with_the_secret_saved_in_connections(): void
    {
        config(['webmail.provider' => 'mock']);
        $secret = str_repeat('w', 48);
        app(ConnectionConfiguration::class)->save(['worker_secret' => $secret], User::firstOrFail()->id);
        $this->app['auth']->forgetGuards();
        $time = (string) time();
        $nonce = 'fictional-nonce-0001';
        $signature = hash_hmac('sha256', "$time\n$nonce\nPOST\n/internal/sync\n", $secret);

        $this->call('POST', '/internal/sync', [], [], [], [
            'HTTP_X_WEBMAIL_TIME' => $time, 'HTTP_X_WEBMAIL_NONCE' => $nonce, 'HTTP_X_WEBMAIL_SIGNATURE' => $signature,
        ])->assertOk();
        $this->call('POST', '/internal/sync', [], [], [], [
            'HTTP_X_WEBMAIL_TIME' => $time, 'HTTP_X_WEBMAIL_NONCE' => 'fictional-nonce-0002', 'HTTP_X_WEBMAIL_SIGNATURE' => str_repeat('0', 64),
        ])->assertUnauthorized();
    }

    public function test_refresh_reports_inbox_mail_newer_than_the_page_even_when_the_worker_imported_it(): void
    {
        config(['webmail.provider' => 'mock']);
        $user = User::firstOrFail();
        $box = Mailbox::create(['name' => 'Fictional desk', 'email' => 'desk@example.test']);
        $box->users()->attach($user, ['can_send' => true]);
        $message = fn (string $folder) => Message::create(['mailbox_id' => $box->id, 'thread_id' => 'fictional-'.$folder.random_int(1, 99999),
            'folder' => $folder, 'from_email' => 'partner@example.net', 'to' => ['desk@example.test'], 'cc' => [],
            'subject' => 'Fictional', 'body_text' => 'Fictional.', 'raw_mime' => 'Subject: Fictional']);
        $seen = $message('inbox');
        $this->get('/mail/'.$box->id)->assertInertia(fn (Assert $page) => $page->where('newest_message_id', $seen->id));

        $arrived = $message('inbox');
        $message('sent');

        $this->postJson('/sync', ['mailbox_id' => $box->id, 'since' => $seen->id])->assertOk()
            ->assertJsonPath('imported', 0)->assertJsonPath('new', 1)->assertJsonPath('newest', $arrived->id + 1);
        $this->postJson('/sync', ['mailbox_id' => $box->id])->assertOk()->assertJsonPath('new', 0);
    }

    public function test_refresh_says_nothing_about_a_mailbox_the_account_cannot_open(): void
    {
        config(['webmail.provider' => 'mock']);
        $other = Mailbox::create(['name' => 'Someone else', 'email' => 'else@example.test']);

        $this->postJson('/sync', ['mailbox_id' => $other->id, 'since' => 0])->assertOk()
            ->assertJsonMissingPath('new')->assertJsonMissingPath('newest');
    }
}
