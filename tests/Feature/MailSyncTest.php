<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    public function test_refresh_with_the_local_simulator_still_reports_a_simulated_check(): void
    {
        config(['webmail.provider' => 'mock']);

        $this->postJson('/sync')->assertOk()->assertJsonPath('simulated', true);
    }
}
