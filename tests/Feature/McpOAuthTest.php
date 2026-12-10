<?php

namespace Tests\Feature;

use App\Mcp\McpClients;
use App\Models\Address;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\AdminMailboxes;
use App\Services\McpApps;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->member = User::factory()->create(['email' => 'robin@example.test']);
        $box = Mailbox::create(['name' => 'Fictional studio', 'email' => 'studio@example.test']);
        $box->users()->attach($this->member, ['can_send' => true]);
        Address::create(['mailbox_id' => $box->id, 'email' => 'studio@example.test', 'active' => true]);
    }

    private function register(string $redirect = self::REDIRECT): TestResponse
    {
        return $this->postJson('/oauth/register', ['client_name' => 'Fictional assistant', 'redirect_uris' => [$redirect]]);
    }

    /** @return array{client_id: string, access_token: string, refresh_token: string} */
    private function authorize(): array
    {
        $clientId = $this->register()->assertCreated()->json('client_id');
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $query = http_build_query(['client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 'fictional-state', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256']);

        $consent = $this->actingAs($this->member)->get('/oauth/authorize?'.$query)->assertOk();
        $consent->assertInertia(fn (AssertableInertia $page) => $page->component('oauth/authorize')
            ->where('client.name', 'Fictional assistant')
            ->where('client.destination', 'Claude (claude.ai)')
            ->where('account.email', 'robin@example.test'));
        $this->assertStringContainsString("form-action 'self' https://claude.ai;", (string) $consent->headers->get('Content-Security-Policy'));
        $authorization = $consent->viewData('page')['props']['authorization'];

        $approved = $this->post($authorization['url'], ['auth_token' => $authorization['auth_token'], 'state' => 'fictional-state', 'client_id' => $clientId])->assertRedirect();
        parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $params);
        $this->assertStringStartsWith(self::REDIRECT.'?', (string) $approved->headers->get('Location'));
        $this->assertSame('fictional-state', $params['state']);

        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'code' => $params['code']])->assertOk();

        return ['client_id' => $clientId, 'access_token' => $token->json('access_token'), 'refresh_token' => $token->json('refresh_token')];
    }

    /** @param array<string, mixed> $params */
    private function mcp(?string $token, string $method, array $params = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $headers = ['Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        $response = $this->postJson('/mcp/mail', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], $headers);
        $this->app['auth']->shouldUse('web');

        return $response;
    }

    public function test_discovery_points_clients_at_this_authorization_server(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp/mail')->assertOk()
            ->assertJsonPath('resource', url('/mcp/mail'))
            ->assertJsonPath('authorization_servers.0', url('/'))
            ->assertJsonPath('scopes_supported', ['mcp:use']);
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
        $this->mcp(null, 'tools/list')->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp/mail').'"');
    }

    /** @return array<string, array{string}> */
    public static function supportedClientRedirects(): array
    {
        return [
            'Claude' => ['https://claude.ai/api/mcp/auth_callback'],
            'Claude (claude.com)' => ['https://claude.com/api/mcp/auth_callback'],
            'Claude Code' => ['http://localhost:49152/callback'],
            'ChatGPT' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
            'ChatGPT callback id' => ['https://chatgpt.com/connector/oauth/abc123'],
            'Codex' => ['http://127.0.0.1:1455/callback'],
            'Gemini' => ['https://oauth-redirect.googleusercontent.com/r/user_bound_custom-mcp-1'],
            'Gemini sandbox' => ['https://oauth-redirect-sandbox.googleusercontent.com/a/user_bound_custom-mcp-1'],
            'Gemini test' => ['https://oauth-redirect-test.googleusercontent.com/r/user_bound_custom-mcp-1'],
            'Gemini CLI' => ['http://localhost:7777/oauth/callback'],
            'VS Code' => ['https://vscode.dev/redirect'],
            'VS Code Insiders' => ['https://insiders.vscode.dev/redirect'],
            'VS Code loopback' => ['http://127.0.0.1:33418'],
            'Cursor deeplink' => ['cursor://anysphere.cursor-mcp/oauth/callback'],
            'Cursor desktop' => ['http://localhost:8787/callback'],
            'Cursor cloud agents' => ['https://www.cursor.com/agents/mcp/oauth/callback'],
        ];
    }

    #[DataProvider('supportedClientRedirects')]
    public function test_registration_accepts_supported_ai_apps(string $redirect): void
    {
        $this->register($redirect)->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none');
    }

    /** @return array<string, array{string}> */
    public static function refusedRedirects(): array
    {
        return [
            'unknown site' => ['https://evil.example/callback'],
            'look-alike host' => ['https://claude.ai.evil.example/callback'],
            'other path on claude.ai' => ['https://claude.ai/some/other/page'],
            'other path on chatgpt.com' => ['https://chatgpt.com/share/abc'],
            'any Google project redirect' => ['https://oauth-redirect.googleusercontent.com/r/attacker-project'],
            'other path on vscode.dev' => ['https://vscode.dev/github/attacker/repo'],
            'other path on cursor.com' => ['https://www.cursor.com/blog'],
            'unlisted app scheme' => ['vscode://vscode.github-authentication/did-authenticate'],
            'credentials in loopback' => ['http://user:pass@localhost/callback'],
            'wildcard' => ['*'],
        ];
    }

    #[DataProvider('refusedRedirects')]
    public function test_registration_refuses_unknown_sites_and_paths(string $redirect): void
    {
        $this->register($redirect)->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function test_registrations_never_approved_are_pruned_after_a_day(): void
    {
        $unused = $this->register()->json('client_id');
        $grant = $this->authorize();
        DB::table('oauth_clients')->update(['created_at' => now()->subDays(2)]);

        $this->register('http://localhost:5000/callback')->assertCreated();

        $this->assertDatabaseMissing('oauth_clients', ['id' => $unused]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $grant['client_id']]);
    }

    public function test_only_successful_registrations_count_toward_the_daily_ceiling(): void
    {
        $this->register('https://evil.example/callback')->assertStatus(400);
        $this->assertSame(0, RateLimiter::attempts('mcp-oauth-registered'));
        $this->register()->assertCreated();
        $this->assertSame(1, RateLimiter::attempts('mcp-oauth-registered'));

        RateLimiter::increment('mcp-oauth-registered', 86400, 999);
        $this->register()->assertStatus(429);
    }

    public function test_refresh_after_disconnect_is_refused(): void
    {
        $grant = $this->authorize();
        app(McpApps::class)->disconnect($this->member, $grant['client_id']);
        $this->app['auth']->forgetGuards();

        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $grant['refresh_token'], 'client_id' => $grant['client_id']])
            ->assertStatus(400);
        $this->assertSame(1, DB::table('mcp_token_lock')->count());
    }

    public function test_token_lock_blocks_a_second_connection(): void
    {
        $driver = DB::connection()->getDriverName();
        if (! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $this->markTestSkipped('Row locks need MySQL, MariaDB or PostgreSQL.');
        }
        config(['database.connections.mcp_second' => config('database.connections.'.config('database.default'))]);
        $second = DB::connection('mcp_second');
        $driver === 'pgsql' ? $second->statement("SET lock_timeout = '1s'") : $second->statement('SET SESSION innodb_lock_wait_timeout = 1');

        DB::transaction(function () use ($second) {
            app(McpApps::class)->lockTokens();
            try {
                $second->transaction(fn () => $second->table('mcp_token_lock')->where('id', 1)->lockForUpdate()->first());
                $this->fail('A second connection took the token lock while it was held.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        });
        DB::purge('mcp_second');
    }

    public function test_authorization_requires_s256(): void
    {
        $clientId = $this->register()->json('client_id');
        $query = http_build_query(['client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'plain']);

        $this->actingAs($this->member)->get('/oauth/authorize?'.$query)->assertStatus(400);
    }

    public function test_sign_in_resumes_consent_as_a_full_page(): void
    {
        $clientId = $this->register()->json('client_id');
        $query = http_build_query(['client_id' => $clientId, 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
            'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use', 'state' => 's']);
        $this->get('/oauth/authorize?'.$query)->assertRedirect('/login');

        $this->post('/login', ['email' => $this->member->email, 'password' => 'password'], ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', url('/oauth/authorize?'.$query));
    }

    public function test_one_refused_address_refuses_the_whole_registration(): void
    {
        $this->postJson('/oauth/register', ['client_name' => 'Mixed', 'redirect_uris' => [self::REDIRECT, 'https://oauth-redirect.googleusercontent.com/r/attacker-project']])
            ->assertStatus(400);
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function test_extra_schemes_cannot_widen_to_web_schemes(): void
    {
        $this->assertSame(['cursor', 'vscode'], McpClients::customSchemes('https, vscode, javascript,data, *'));
        $this->assertSame(['https://apps.example.org'], McpClients::origins('https://apps.example.org, http://plain.example.org, https://x.example.org/path, *'));
    }

    public function test_a_new_approval_starts_with_sending_off(): void
    {
        $grant = $this->authorize();
        app(McpApps::class)->setSend($this->member, $grant['client_id'], true);

        $query = http_build_query(['client_id' => $grant['client_id'], 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'prompt' => 'consent']);
        $this->actingAs($this->member)->get('/oauth/authorize?'.$query)->assertOk();

        $this->assertFalse(app(McpApps::class)->canSend($this->member, $grant['client_id']));
    }

    public function test_prompt_login_does_not_sign_the_person_out(): void
    {
        $clientId = $this->register()->json('client_id');
        $query = http_build_query(['client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'prompt' => 'login']);

        $this->actingAs($this->member)->get('/oauth/authorize?'.$query)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('oauth/authorize'));
        $this->assertAuthenticatedAs($this->member);
    }

    public function test_forgotten_password_recovery_ends_app_access(): void
    {
        $grant = $this->authorize();
        auth()->guard('web')->logout();

        $this->withSession(['webmail.reset_user' => ['id' => $this->member->id, 'until' => now()->addMinutes(10)->timestamp]])
            ->post('/reset-password', ['password' => 'fictional-recovered-pass', 'password_confirmation' => 'fictional-recovered-pass'])
            ->assertRedirect();
        $this->mcp($grant['access_token'], 'tools/list')->assertUnauthorized();
    }

    public function test_consent_names_the_real_destination_and_allows_its_scheme(): void
    {
        $clientId = $this->register('cursor://anysphere.cursor-mcp/oauth/callback')->json('client_id');
        $query = http_build_query(['client_id' => $clientId, 'redirect_uri' => 'cursor://anysphere.cursor-mcp/oauth/callback', 'response_type' => 'code',
            'scope' => 'mcp:use', 'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']);

        $consent = $this->actingAs($this->member)->get('/oauth/authorize?'.$query)->assertOk();
        $consent->assertInertia(fn (AssertableInertia $page) => $page->where('client.destination', 'Cursor on this computer'));
        $this->assertStringContainsString("form-action 'self' cursor:;", (string) $consent->headers->get('Content-Security-Policy'));
    }

    public function test_approved_app_can_call_tools_until_disconnected(): void
    {
        $grant = $this->authorize();

        $this->mcp($grant['access_token'], 'tools/list')->assertOk()
            ->assertJsonFragment(['name' => 'list-mailboxes'])
            ->assertJsonFragment(['name' => 'send-draft']);
        $this->mcp($grant['access_token'], 'tools/call', ['name' => 'list-mailboxes', 'arguments' => (object) []])->assertOk()
            ->assertJsonPath('result.structuredContent.mailboxes.0.email', 'studio@example.test');

        $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => time()])
            ->get('/settings/connected-apps')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('settings/connected-apps')
                ->where('apps.0.name', 'Fictional assistant')
                ->where('apps.0.destination', 'Claude (claude.ai)')
                ->where('apps.0.can_send', false));

        $this->put('/settings/connected-apps/'.$grant['client_id'], ['can_send' => true])->assertRedirect();
        $this->assertDatabaseHas('mcp_app_permissions', ['user_id' => $this->member->id, 'client_id' => $grant['client_id'], 'can_send' => true]);
        $this->assertDatabaseHas('audit_events', ['action' => 'mcp.app_send_enabled']);

        $this->delete('/settings/connected-apps/'.$grant['client_id'])->assertRedirect();
        $this->assertDatabaseMissing('mcp_app_permissions', ['client_id' => $grant['client_id']]);
        $this->assertDatabaseHas('audit_events', ['action' => 'mcp.app_disconnected']);
        $this->mcp($grant['access_token'], 'tools/list')->assertUnauthorized();
        $this->assertSame(0, DB::table('oauth_refresh_tokens')->where('revoked', false)->count());
    }

    public function test_enabling_send_needs_a_recent_password_confirmation(): void
    {
        $grant = $this->authorize();

        $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => time() - 20000])
            ->put('/settings/connected-apps/'.$grant['client_id'], ['can_send' => true])->assertRedirect('/settings/connected-apps');
        $this->assertDatabaseCount('mcp_app_permissions', 0);
        $this->get('/settings/connected-apps')->assertRedirect();
    }

    public function test_send_switch_cannot_target_an_app_that_is_not_connected(): void
    {
        $clientId = $this->register()->json('client_id');

        $this->actingAs($this->member)->withSession(['auth.password_confirmed_at' => time()])
            ->put('/settings/connected-apps/'.$clientId, ['can_send' => true])->assertNotFound();
    }

    public function test_suspension_and_password_changes_end_app_access(): void
    {
        $grant = $this->authorize();
        $this->member->forceFill(['active' => false])->save();
        $this->mcp($grant['access_token'], 'tools/list')->assertForbidden();
        $this->member->forceFill(['active' => true])->save();

        $owner = User::factory()->create();
        $owner->forceFill(['role' => 'owner'])->save();
        app(AdminMailboxes::class)->revokeSessions($owner, $this->member);
        $this->mcp($grant['access_token'], 'tools/list')->assertUnauthorized();
    }

    public function test_denied_consent_returns_an_error_to_the_app(): void
    {
        $clientId = $this->register()->json('client_id');
        $query = http_build_query(['client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']);
        $authorization = $this->actingAs($this->member)->get('/oauth/authorize?'.$query)->viewData('page')['props']['authorization'];

        $denied = $this->delete($authorization['url'], ['auth_token' => $authorization['auth_token'], 'state' => 's', 'client_id' => $clientId])->assertRedirect();
        $this->assertStringContainsString('error=access_denied', (string) $denied->headers->get('Location'));
        $this->assertDatabaseCount('oauth_access_tokens', 0);
    }

    public function test_guests_are_sent_to_sign_in_before_consent(): void
    {
        $clientId = $this->register()->json('client_id');
        $query = http_build_query(['client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use',
            'state' => 's', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']);

        $this->get('/oauth/authorize?'.$query)->assertRedirect('/login');
        parse_str($query, $sorted);
        ksort($sorted);
        $this->post('/login', ['email' => $this->member->email, 'password' => 'password'])->assertRedirect('/oauth/authorize?'.http_build_query($sorted));
    }

    public function test_consent_opens_as_a_full_page_so_its_policy_applies(): void
    {
        $clientId = $this->register()->json('client_id');
        $url = '/oauth/authorize?'.http_build_query(['client_id' => $clientId, 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
            'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'mcp:use', 'state' => 's']);

        $this->actingAs($this->member)->get($url, ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', url($url));
    }

    public function test_changing_the_password_ends_app_access(): void
    {
        $grant = $this->authorize();

        $this->actingAs($this->member)->put('/settings/password', ['current_password' => 'password', 'password' => 'fictional-new-pass', 'password_confirmation' => 'fictional-new-pass'])
            ->assertSessionHasNoErrors();
        $this->mcp($grant['access_token'], 'tools/list')->assertUnauthorized();
    }

    public function test_nothing_is_exposed_unless_enabled(): void
    {
        $set = function (string $value): void {
            putenv('WEBMAIL_MCP_ENABLED='.$value);
            $_ENV['WEBMAIL_MCP_ENABLED'] = $_SERVER['WEBMAIL_MCP_ENABLED'] = $value;
        };
        $registersRoutes = Passport::$registersRoutes;
        $set('false');
        try {
            $this->refreshApplication();
            $this->postJson('/mcp/mail', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertNotFound();
            $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertNotFound();
            $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
            $this->get('/oauth/authorize')->assertNotFound();
            $this->get('/settings/connected-apps')->assertNotFound();
        } finally {
            $set('true');
            Passport::$registersRoutes = $registersRoutes;
        }
    }
}
