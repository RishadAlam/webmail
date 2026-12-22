<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PasswordConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirm_password_screen_can_be_rendered()
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('password.confirm'));

        $response->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->component('auth/confirm-password'),
        );
    }

    public function test_other_throttled_requests_do_not_use_up_password_confirmation_attempts()
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        foreach (range(1, 8) as $ignored) {
            $this->get('/messages/999999/sender-photo')->assertNotFound();
        }

        foreach (range(1, 6) as $ignored) {
            $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect();
        }
        $this->post(route('password.confirm.store'), ['password' => 'password'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('password.confirm.store'), ['password' => 'password'])->assertTooManyRequests();
    }

    public function test_password_confirmation_requires_authentication()
    {
        $response = $this->get(route('password.confirm'));

        $response->assertRedirect(route('login'));
    }
}
