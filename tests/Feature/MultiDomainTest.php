<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Domain;
use App\Models\Mailbox;
use App\Models\User;
use App\Services\DraftMime;
use App\Services\MailDomains;
use App\Services\RecipientDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MultiDomainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'webmail.test']);
    }

    private function owner(): User
    {
        $owner = User::factory()->withTwoFactor()->create(['role' => 'owner', 'email' => 'owner@webmail.test']);
        $this->actingAs($owner)->withSession(['webmail.mfa_user' => $owner->id]);

        return $owner;
    }

    public function test_only_an_administrator_with_session_two_step_can_add_or_remove_domains(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member)->postJson('/admin/domains', ['name' => 'second-fictional.test'])->assertForbidden();
        $owner = User::factory()->withTwoFactor()->create(['role' => 'owner']);
        $this->actingAs($owner)->postJson('/admin/domains', ['name' => 'second-fictional.test'])->assertForbidden();
        $this->assertDatabaseCount('domains', 0);

        $this->withSession(['webmail.mfa_user' => $owner->id]);
        $this->postJson('/admin/domains', ['name' => 'Second-Fictional.TEST'])->assertCreated()
            ->assertJsonPath('name', 'second-fictional.test')
            ->assertJsonPath('domains', ['webmail.test', 'second-fictional.test']);
        $this->assertDatabaseHas('audit_events', ['action' => 'domain.added', 'target' => 'second-fictional.test']);

        $domain = Domain::firstOrFail();
        $this->actingAs($member)->deleteJson('/admin/domains/'.$domain->id)->assertForbidden();
        $this->actingAs($owner)->withSession(['webmail.mfa_user' => $owner->id])->deleteJson('/admin/domains/'.$domain->id)->assertOk()
            ->assertJsonPath('domains', ['webmail.test']);
        $this->assertDatabaseHas('audit_events', ['action' => 'domain.removed', 'target' => 'second-fictional.test']);
    }

    public function test_webmail_sets_no_limit_on_the_number_of_domains(): void
    {
        $this->owner();
        foreach (range(1, 6) as $n) {
            $this->postJson('/admin/domains', ['name' => "fictional-$n.test"])->assertCreated();
        }
        $this->assertCount(7, app(MailDomains::class)->all());
    }

    public function test_domain_names_are_validated_and_not_duplicated(): void
    {
        $this->owner();
        foreach (['https://second.test', 'person@second.test', 'localhost', '-bad-.test', '192.0.2.1', 'webmail.test'] as $name) {
            $this->postJson('/admin/domains', ['name' => $name])->assertUnprocessable();
        }
        $this->postJson('/admin/domains', ['name' => 'second-fictional.test'])->assertCreated();
        $this->postJson('/admin/domains', ['name' => 'second-fictional.test'])->assertUnprocessable();
        $this->assertDatabaseCount('domains', 1);
    }

    public function test_production_refuses_reserved_domains(): void
    {
        $owner = User::factory()->withTwoFactor()->create(['role' => 'owner']);
        $this->app['env'] = 'production';
        try {
            app(MailDomains::class)->add($owner, 'mail.example.com');
            $this->fail('A reserved domain was accepted in production.');
        } catch (HttpException $error) {
            $this->assertSame(422, $error->getStatusCode());
        }
        $this->assertSame('fictional-company.org', app(MailDomains::class)->add($owner, 'fictional-company.org')->name);
    }

    public function test_addresses_can_be_created_on_an_added_domain_and_block_its_removal(): void
    {
        $owner = $this->owner();
        $this->postJson('/admin/domains', ['name' => 'second-fictional.test'])->assertCreated();
        $this->postJson('/admin/people', ['name' => 'Ava Fictional', 'address' => 'ava', 'domain' => 'second-fictional.test', 'password' => 'a-fictional-password'])
            ->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'ava@second-fictional.test']);
        $this->assertDatabaseHas('addresses', ['email' => 'ava@second-fictional.test']);

        $this->postJson('/admin/people', ['name' => 'Nobody', 'address' => 'nobody', 'domain' => 'not-ours.test', 'password' => 'a-fictional-password'])
            ->assertUnprocessable();
        $this->postJson('/admin/people', ['name' => 'Sam Fictional', 'address' => 'sam', 'password' => 'a-fictional-password'])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'sam@webmail.test']);

        $box = Mailbox::where('email', 'sam@webmail.test')->firstOrFail();
        $this->postJson('/admin/mailboxes/'.$box->id.'/aliases', ['address' => 'sales', 'domain' => 'second-fictional.test'])->assertCreated();
        $this->assertDatabaseHas('addresses', ['email' => 'sales@second-fictional.test', 'mailbox_id' => $box->id]);

        $domain = Domain::where('name', 'second-fictional.test')->firstOrFail();
        $this->deleteJson('/admin/domains/'.$domain->id)->assertUnprocessable();
        $this->assertDatabaseHas('domains', ['name' => 'second-fictional.test']);

        $this->get('/admin')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('limits.domains', ['webmail.test', 'second-fictional.test'])
            ->where('setup.domains.1.name', 'second-fictional.test')
            ->where('setup.domains.1.addresses', 2)
            ->where('setup.domains.1.cloudflare', 'mock')
            ->where('setup.domains.0.primary', true)
            ->where('setup.domains.0.id', null));
    }

    public function test_directory_snapshot_covers_every_domain_and_rejects_foreign_addresses(): void
    {
        Domain::create(['name' => 'second-fictional.test']);
        foreach (['mira@webmail.test', 'ava@second-fictional.test'] as $email) {
            $box = Mailbox::create(['name' => 'Fictional mailbox', 'email' => $email]);
            Address::create(['mailbox_id' => $box->id, 'email' => $email, 'active' => true, 'directory_status' => 'pending']);
        }
        $this->assertSame('simulated', app(RecipientDirectory::class)->sync()['status']);

        $box = Mailbox::create(['name' => 'Foreign mailbox', 'email' => 'eve@not-ours.test']);
        Address::create(['mailbox_id' => $box->id, 'email' => 'eve@not-ours.test', 'active' => true, 'directory_status' => 'pending']);
        $this->assertSame('failed', app(RecipientDirectory::class)->status()['status']);
    }

    public function test_recovery_email_cannot_be_on_any_webmail_domain(): void
    {
        Http::preventStrayRequests();
        $this->owner();
        Domain::create(['name' => 'second-fictional.test']);
        $member = User::factory()->create(['email' => 'member@webmail.test']);
        $this->putJson('/admin/people/'.$member->id.'/recovery-email', ['email' => 'member@second-fictional.test', 'current_password' => 'password'])
            ->assertUnprocessable();
        $this->assertNull($member->fresh()->recovery_email);

        $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()])
            ->postJson('/settings/recovery-email', ['email' => 'member@second-fictional.test'])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_message_ids_use_the_senders_domain(): void
    {
        Domain::create(['name' => 'second-fictional.test']);
        $this->assertSame('second-fictional.test', DraftMime::messageIdDomain('ava@Second-Fictional.test'));
        $this->assertSame('webmail.test', DraftMime::messageIdDomain('sam@webmail.test'));
        $this->assertSame('webmail.test', DraftMime::messageIdDomain('stranger@not-ours.test'));
        $this->assertSame('webmail.test', DraftMime::messageIdDomain(null));
    }

    public function test_cloudflare_and_resend_checks_report_each_domain(): void
    {
        Http::preventStrayRequests();
        $this->owner();
        config(['webmail.provider' => 'resend', 'webmail.domain' => 'fictional-primary.org']);
        Domain::create(['name' => 'fictional-second.org']);
        Domain::create(['name' => 'fictional-third.org']);
        $zone = str_repeat('b', 32);
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->putJson('/admin/connections', ['cloudflare_token' => 'fictional_cloudflare_read_token', 'resend_management_key' => 're_fictional_management_key'])->assertOk();
        Http::fake([
            'https://api.cloudflare.com/client/v4/zones?*' => Http::response(['success' => true, 'result' => [['id' => $zone, 'name' => 'fictional-primary.org']], 'result_info' => ['total_pages' => 1]]),
            'https://api.cloudflare.com/client/v4/zones/'.$zone.'/dns_records?*' => Http::response(['success' => true, 'result' => [], 'result_info' => ['total_pages' => 1]]),
            'https://api.resend.com/usage' => Http::response(['emails' => [
                'daily' => ['used' => 1, 'limit' => 100, 'resets_at' => now()->addDay()->toIso8601String()],
                'monthly' => ['used' => 1, 'limit' => 3000, 'resets_at' => now()->addMonth()->toIso8601String()],
            ]]),
            'https://api.resend.com/domains*' => Http::response(['object' => 'list', 'data' => [
                ['id' => 'fictional-1', 'name' => 'fictional-primary.org', 'status' => 'verified'],
                ['id' => 'fictional-2', 'name' => 'fictional-second.org', 'status' => 'pending'],
            ]]),
        ]);

        $cloudflare = $this->postJson('/admin/connections/cloudflare/test')->assertUnprocessable()
            ->assertJsonPath('checks.cloudflare.status', 'failed')->json('checks.cloudflare');
        $this->assertSame(['fictional-primary.org' => 'readable', 'fictional-second.org' => 'not_found', 'fictional-third.org' => 'not_found'], $cloudflare['domains']);
        $this->assertStringContainsString('fictional-second.org, fictional-third.org', $cloudflare['error']);
        $resend = $this->postJson('/admin/connections/resend_management/test')->assertOk()
            ->assertJsonPath('checks.resend_management.status', 'checked')->json('checks.resend_management');
        $this->assertSame(['fictional-primary.org' => 'verified', 'fictional-second.org' => 'pending', 'fictional-third.org' => 'not_found'], $resend['domains']);
        $this->get('/admin')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('setup.domains.1.name', 'fictional-second.org')
            ->where('setup.domains.1.cloudflare', 'not_found')
            ->where('setup.domains.1.resend', 'pending'));

        Domain::create(['name' => 'fictional-fourth.org']);
        $this->getJson('/admin/connections')->assertOk()->assertJsonPath('checks.resend_management.status', 'unchecked');
    }
}
