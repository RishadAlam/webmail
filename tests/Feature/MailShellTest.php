<?php

namespace Tests\Feature;

use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MailShellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'webmail.test']);
    }

    public function test_settings_pages_share_the_last_opened_mailbox_with_its_counts(): void
    {
        $user = User::factory()->create(['email' => 'shell@webmail.test']);
        $first = $this->mailbox($user, 'first@webmail.test');
        $second = $this->mailbox($user, 'second@webmail.test');
        Message::create(['mailbox_id' => $second->id, 'thread_id' => 'shell-1', 'message_id' => '<shell-1@example.net>', 'from_name' => 'Fictional sender', 'from_email' => 'sender@example.net', 'to' => [$second->email], 'cc' => [], 'subject' => 'Fictional', 'body_text' => 'Fictional', 'raw_mime' => 'Subject: Fictional', 'is_read' => false, 'labels' => [], 'logical_bytes' => 10]);

        $this->actingAs($user)->get('/mail/'.$second->id)->assertOk();
        $this->get('/settings/mail')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('mail_shell.mailbox.id', $second->id)
            ->has('mail_shell.mailboxes', 2)
            ->where('mail_shell.counts.unread', 1)
            ->where('mail_shell.mailboxes', fn ($boxes) => collect($boxes)->pluck('id')->sort()->values()->all() === [$first->id, $second->id]));
    }

    public function test_shell_never_exposes_another_users_mailbox_and_is_absent_outside_settings(): void
    {
        $owner = User::factory()->create(['email' => 'owner-shell@webmail.test']);
        $foreign = $this->mailbox($owner, 'foreign@webmail.test');
        $user = User::factory()->create(['email' => 'member-shell@webmail.test']);
        $own = $this->mailbox($user, 'own@webmail.test');

        $this->actingAs($user)->get('/settings/organization/'.$foreign->id)->assertForbidden();
        $this->get('/settings/mail')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('mail_shell.mailbox.id', $own->id)
            ->has('mail_shell.mailboxes', 1));
        $this->get('/mail/'.$own->id)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('mail_shell', null));
    }

    private function mailbox(User $user, string $email): Mailbox
    {
        $box = Mailbox::create(['name' => 'Fictional mailbox', 'email' => $email]);
        $box->users()->attach($user, ['can_send' => true]);

        return $box;
    }
}
