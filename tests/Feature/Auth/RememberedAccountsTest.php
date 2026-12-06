<?php

namespace Tests\Feature\Auth;

use App\Models\RememberedAccount;
use App\Models\User;
use App\Services\SignedInAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Tests\TestCase;

class RememberedAccountsTest extends TestCase
{
    use RefreshDatabase;

    private ?string $device = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function send(string $uri, array $data = []): TestResponse
    {
        $response = ($this->device === null ? $this : $this->withCookie(SignedInAccounts::COOKIE, $this->device))->post($uri, $data);
        $cookie = $response->getCookie(SignedInAccounts::COOKIE);
        if ($cookie !== null) {
            $this->device = $cookie->getExpiresTime() > time() ? $cookie->getValue() : null;
        }
        $this->app['auth']->forgetGuards();

        return $response;
    }

    private function signIn(User $user, bool $stay = true): void
    {
        $this->send('/login', ['email' => $user->email, 'password' => 'password'] + ($stay ? ['remember' => '1'] : []));
    }

    private function expireSession(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    /** @return list<int> */
    private function listedIds(): array
    {
        $this->app['request']->cookies->set(SignedInAccounts::COOKIE, (string) $this->device);

        return array_column(app(SignedInAccounts::class)->list(), 'id');
    }

    public function test_accounts_that_stay_signed_in_survive_the_session_and_can_be_switched_to(): void
    {
        $first = User::factory()->create(['email' => 'first@webmail.test']);
        $second = User::factory()->create(['email' => 'second@webmail.test']);
        $this->signIn($first);
        $firstToken = $first->fresh()->remember_token;
        $this->send('/accounts/add')->assertRedirect('/login');
        $this->signIn($second);

        $this->assertSame($firstToken, $first->fresh()->remember_token);
        $this->assertNotNull($this->device);

        $this->expireSession();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $this->listedIds());

        $recaller = $this->app['auth']->guard('web')->getRecallerName();
        $this->send('/accounts/'.$first->id.'/switch')->assertRedirect('/mail')->assertCookie($recaller);
        $this->assertAuthenticatedAs($first);
    }

    public function test_accounts_signed_in_without_staying_are_not_kept_on_the_device(): void
    {
        $first = User::factory()->create(['email' => 'first@webmail.test']);
        $second = User::factory()->create(['email' => 'second@webmail.test']);
        $this->signIn($first);
        $this->send('/accounts/add');
        $this->signIn($second, stay: false);

        $this->expireSession();
        $this->assertSame([$first->id], $this->listedIds());
        $this->send('/accounts/'.$second->id.'/switch')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_a_password_change_or_sign_out_ends_remembered_accounts(): void
    {
        $first = User::factory()->create(['email' => 'first@webmail.test']);
        $second = User::factory()->create(['email' => 'second@webmail.test']);
        $this->signIn($first);
        $this->send('/accounts/add');
        $this->signIn($second);

        $first->forceFill(['password' => 'a-new-fictional-password'])->save();
        $this->expireSession();
        $this->assertSame([$second->id], $this->listedIds());
        $this->send('/accounts/'.$first->id.'/switch')->assertRedirect('/login');

        $this->send('/accounts/'.$second->id.'/switch')->assertRedirect('/mail');
        $this->send('/logout');
        $this->assertDatabaseCount('remembered_accounts', 0);
        $this->expireSession();
        $this->send('/accounts/'.$second->id.'/switch')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_forgetting_one_account_keeps_the_others(): void
    {
        $first = User::factory()->create(['email' => 'first@webmail.test']);
        $second = User::factory()->create(['email' => 'second@webmail.test']);
        $this->signIn($first);
        $this->send('/accounts/add');
        $this->signIn($second);

        $this->send('/accounts/'.$second->id.'/forget')->assertRedirect('/login');
        $this->expireSession();
        $this->assertSame([$first->id], $this->listedIds());
        $this->send('/accounts/'.$first->id.'/switch')->assertRedirect('/mail');
        $this->assertAuthenticatedAs($first);
    }

    public function test_a_device_token_sent_before_sign_in_is_replaced(): void
    {
        $user = User::factory()->create(['email' => 'first@webmail.test']);
        $planted = str_repeat('ab', 32);
        $this->device = $planted;
        $this->signIn($user);

        $this->assertNotNull($this->device);
        $this->assertNotSame($planted, $this->device);
        $this->assertDatabaseMissing('remembered_accounts', ['device_hash' => hash('sha256', $planted)]);
        $this->assertDatabaseHas('remembered_accounts', ['device_hash' => hash('sha256', (string) $this->device), 'user_id' => $user->id]);
    }

    public function test_turning_off_two_step_drops_the_second_step_proof_on_devices(): void
    {
        $user = User::factory()->withTwoFactor()->create();
        RememberedAccount::create(['device_hash' => str_repeat('0', 64), 'user_id' => $user->id, 'password_fingerprint' => str_repeat('0', 64),
            'auth_version' => 0, 'mfa' => true, 'last_used_at' => now(), 'expires_at' => now()->addDay()]);

        event(new TwoFactorAuthenticationDisabled($user));

        $this->assertFalse(RememberedAccount::where('user_id', $user->id)->value('mfa'));
    }
}
