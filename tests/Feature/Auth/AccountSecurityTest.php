<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\AccountCodes;
use App\Services\SystemMailer;
use App\Services\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** @var list<array{to:string, text:string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'webmail.test']);
        $this->sent = [];
        $mailer = \Mockery::mock(SystemMailer::class);
        $mailer->shouldReceive('send')->andReturnUsing(function (string $to, string $subject, string $text) {
            $this->sent[] = ['to' => $to, 'text' => $text];

            return true;
        });
        $this->app->instance(SystemMailer::class, $mailer);
    }

    private function owner(): User
    {
        $owner = User::factory()->withTwoFactor()->create(['role' => 'owner', 'email' => 'owner@webmail.test']);
        $owner->forceFill(['two_factor_secret' => encrypt(self::SECRET)])->save();

        return $owner;
    }

    private function signIn(User $user): void
    {
        $this->post('/login', ['email' => $user->email, 'password' => 'password']);
        $this->app['auth']->forgetGuards();
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', end($this->sent)['text'], $match);

        return $match[1];
    }

    public function test_a_trusted_device_skips_the_code_and_still_counts_as_two_step_sign_in(): void
    {
        $owner = $this->owner();
        $this->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $response = $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp(self::SECRET), 'trust_device' => '1'])->assertRedirect('/dashboard');
        $token = $response->getCookie(TrustedDevices::COOKIE)?->getValue();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $token);
        $this->assertDatabaseHas('trusted_devices', ['user_id' => $owner->id, 'token_hash' => hash('sha256', (string) $token)]);

        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->withCookie(TrustedDevices::COOKIE, (string) $token)
            ->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->app['auth']->forgetGuards();
        $this->get('/admin')->assertOk();

        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->withCookie(TrustedDevices::COOKIE, str_repeat('a', 64))
            ->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
    }

    public function test_a_trusted_device_needs_the_right_password_and_expires(): void
    {
        $owner = $this->owner();
        $token = str_repeat('b', 64);
        DB::table('trusted_devices')->insert(['user_id' => $owner->id, 'token_hash' => hash('sha256', $token), 'label' => 'Chrome on Linux', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        $this->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/login', ['email' => $owner->email, 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(2)->days();
        $this->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertGuest();
    }

    public function test_forgotten_password_is_reset_with_a_code_sent_to_the_verified_recovery_email(): void
    {
        $owner = $this->owner();
        $owner->forceFill(['recovery_email' => 'owner.personal@example.net', 'recovery_email_verified_at' => now()])->save();
        DB::table('trusted_devices')->insert(['user_id' => $owner->id, 'token_hash' => hash('sha256', 'x'), 'label' => 'Old laptop', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sessions')->insert(['id' => 'fictional-old-session', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);

        $this->post('/forgot-password', ['email' => 'OWNER@webmail.test'])->assertRedirect('/forgot-password/code');
        $this->assertSame('owner.personal@example.net', $this->sent[0]['to']);
        $this->assertStringNotContainsString('password', strtolower(DB::table('account_codes')->value('code_hash')));

        $this->post('/forgot-password/code', ['code' => $this->lastCode() === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->get('/reset-password')->assertRedirect('/forgot-password');
        $this->post('/forgot-password/code', ['code' => $this->lastCode()])->assertRedirect('/reset-password');
        $this->post('/reset-password', ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post('/reset-password', ['password' => 'eightchr', 'password_confirmation' => 'eightchr'])
            ->assertRedirect('/login?email='.rawurlencode($owner->email));

        $this->assertTrue(Hash::check('eightchr', $owner->fresh()->password));
        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertDatabaseMissing('sessions', ['id' => 'fictional-old-session']);
        $this->assertDatabaseCount('account_codes', 0);
        $this->assertGuest();
        $this->post('/login', ['email' => $owner->email, 'password' => 'eightchr'])->assertRedirect('/two-factor-challenge');
    }

    public function test_recovery_does_not_reveal_accounts_and_locks_after_five_wrong_codes(): void
    {
        $member = User::factory()->create(['email' => 'member@webmail.test']);
        $member->forceFill(['recovery_email' => 'member.personal@example.net', 'recovery_email_verified_at' => now()])->save();

        $this->post('/forgot-password', ['email' => 'nobody@webmail.test'])->assertRedirect('/forgot-password/code');
        $this->assertSame([], $this->sent);
        $this->post('/forgot-password/code', ['code' => '123456'])->assertSessionHasErrors('code');

        $this->post('/forgot-password', ['email' => $member->email])->assertRedirect('/forgot-password/code');
        $code = $this->lastCode();
        $wrong = $code === '999999' ? '888888' : '999999';
        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password/code', ['code' => $wrong])->assertSessionHasErrors('code');
        }
        $this->post('/forgot-password/code', ['code' => $code])->assertSessionHasErrors('code');
    }

    public function test_recovery_email_is_added_only_after_its_code_is_entered(): void
    {
        $member = User::factory()->create(['email' => 'member@webmail.test']);
        $this->actingAs($member)->withSession(['auth.password_confirmed_at' => time()]);

        $this->postJson('/settings/recovery-email', ['email' => 'someone@webmail.test'])->assertUnprocessable();
        $this->postJson('/settings/recovery-email', ['email' => 'Member.Personal@example.net'])->assertOk();
        $this->assertSame('member.personal@example.net', $this->sent[0]['to']);
        $this->assertNull($member->fresh()->recovery_email);
        $this->postJson('/settings/recovery-email/verify', ['code' => $this->lastCode()])->assertOk();
        $this->assertSame('member.personal@example.net', $member->fresh()->recovery_email);
        $this->assertNotNull($member->fresh()->recovery_email_verified_at);
        $this->assertStringNotContainsString('member.personal', (string) DB::table('users')->where('id', $member->id)->value('recovery_email'));
    }

    public function test_signed_in_accounts_can_be_switched_without_signing_in_again(): void
    {
        $owner = $this->owner();
        $member = User::factory()->create(['email' => 'member@webmail.test', 'name' => 'Fictional Member']);
        $this->post('/login', ['email' => $owner->email, 'password' => 'password']);
        $this->post('/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp(self::SECRET)]);
        $this->app['auth']->forgetGuards();

        $this->post('/accounts/add')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->assertGuest();
        $this->signIn($member);
        $this->assertAuthenticatedAs($member);
        $this->get('/admin')->assertForbidden();

        $this->post('/accounts/'.$owner->id.'/switch')->assertRedirect('/mail');
        $this->app['auth']->forgetGuards();
        $this->assertAuthenticatedAs($owner);
        $this->get('/admin')->assertOk();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->post('/accounts/'.$member->id.'/switch')->assertRedirect('/mail');
        $this->app['auth']->forgetGuards();
        $this->get('/settings/security')->assertRedirect('/user/confirm-password');
        $this->post('/accounts/'.$owner->id.'/switch')->assertRedirect('/mail');
        $this->app['auth']->forgetGuards();

        $this->post('/accounts/'.$member->id.'/switch')->assertRedirect('/mail');
        $this->app['auth']->forgetGuards();
        $this->assertAuthenticatedAs($member);

        $owner->forceFill(['auth_version' => $owner->auth_version + 1])->save();
        $this->post('/accounts/'.$owner->id.'/switch')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->assertAuthenticatedAs($member);
        $this->post('/accounts/'.$owner->id.'/switch')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->assertAuthenticatedAs($member);

        $stranger = User::factory()->create();
        $this->post('/accounts/'.$stranger->id.'/switch')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->assertAuthenticatedAs($member);

        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->post('/accounts/'.$member->id.'/switch')->assertRedirect('/login');
        $this->app['auth']->forgetGuards();
        $this->assertGuest();
    }

    public function test_admin_can_set_a_members_recovery_email_and_passwords_need_eight_characters(): void
    {
        $owner = $this->owner();
        $member = User::factory()->create(['email' => 'member@webmail.test']);
        $this->actingAs($owner)->withSession(['webmail.mfa_user' => $owner->id]);

        $this->putJson('/admin/people/'.$member->id.'/recovery-email', ['email' => 'member.personal@example.net'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson('/admin/people/'.$member->id.'/recovery-email', ['email' => 'member@webmail.test', 'current_password' => 'password'])->assertUnprocessable();
        $this->putJson('/admin/people/'.$member->id.'/recovery-email', ['email' => 'member.personal@example.net', 'current_password' => 'password'])->assertOk();
        $this->postJson('/admin/people/'.$member->id.'/revoke-sessions')->assertOk();
        $this->assertSame(1, $member->fresh()->auth_version);
        $this->assertSame('member.personal@example.net', $member->fresh()->recovery_email);
        $this->assertDatabaseHas('audit_events', ['action' => 'user.recovery_email_set', 'target' => (string) $member->id]);

        $this->postJson('/admin/people', ['name' => 'Seven', 'address' => 'seven', 'password' => 'sevench'])->assertUnprocessable();
        $this->postJson('/admin/people', ['name' => 'Eight', 'address' => 'eight', 'password' => 'eightchr'])->assertSuccessful();
    }

    public function test_new_codes_do_not_reset_the_hourly_failure_budget(): void
    {
        $member = User::factory()->create(['email' => 'member@webmail.test']);
        $member->forceFill(['recovery_email' => 'member.personal@example.net', 'recovery_email_verified_at' => now()])->save();
        $codes = app(AccountCodes::class);
        $failures = 0;
        while ($failures < AccountCodes::HOURLY_FAILURES) {
            $this->assertSame('sent', $codes->issue($member, 'reset', 'member.personal@example.net'));
            $wrong = $this->lastCode() === '999999' ? '888888' : '999999';
            for ($i = 0; $i < AccountCodes::ATTEMPTS && $failures < AccountCodes::HOURLY_FAILURES; $i++, $failures++) {
                $this->assertFalse($codes->consume($member, 'reset', $wrong));
            }
            $this->travel(AccountCodes::RESEND_SECONDS + 1)->seconds();
        }
        $this->assertSame('wait', $codes->issue($member, 'reset', 'member.personal@example.net'));
        $this->travel(61)->minutes();
        $this->assertSame('sent', $codes->issue($member, 'reset', 'member.personal@example.net'));
        $this->assertSame(true, $codes->consume($member, 'reset', $this->lastCode()));
    }

    public function test_code_emails_per_account_are_capped_without_an_error_page(): void
    {
        $member = User::factory()->create(['email' => 'member@webmail.test']);
        $member->forceFill(['recovery_email' => 'member.personal@example.net', 'recovery_email_verified_at' => now()])->save();
        for ($i = 0; $i < AccountCodes::HOURLY_CODES + 2; $i++) {
            $this->post('/forgot-password', ['email' => $member->email])->assertRedirect('/forgot-password/code');
            $this->travel(301)->seconds();
            $this->app['auth']->forgetGuards();
            $this->flushSession();
        }
        $this->assertCount(AccountCodes::HOURLY_CODES, $this->sent);
    }
}
