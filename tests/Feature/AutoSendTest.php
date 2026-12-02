<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Contact;
use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\SendIntent;
use App\Models\User;
use App\Models\VacationReply;
use App\Providers\Mail\FakeIngressGateway;
use App\Providers\Mail\IngressGateway;
use App\Services\AutoSender;
use App\Services\ImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AutoSendTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Mailbox $box;

    private FakeIngressGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'example.test']);
        $this->user = User::factory()->create(['email' => 'studio-owner@example.test']);
        $this->box = Mailbox::create(['name' => 'Fictional studio', 'email' => 'studio@example.test']);
        $this->box->users()->attach($this->user, ['can_send' => true]);
        Address::create(['mailbox_id' => $this->box->id, 'email' => 'studio@example.test', 'active' => true]);
        $this->gateway = new FakeIngressGateway;
        $this->app->instance(IngressGateway::class, $this->gateway);
        $this->actingAs($this->user);
    }

    private function draft(array $changes = []): Draft
    {
        return Draft::create(['user_id' => $this->user->id, 'mailbox_id' => $this->box->id, 'from_email' => 'studio@example.test',
            'to' => ['friend@example.net'], 'cc' => [], 'bcc' => [], 'subject' => 'Fictional plan', 'body' => '<p>See you then.</p>', ...$changes]);
    }

    private function receive(string $id, string $headers): void
    {
        $raw = $headers."\r\nMessage-ID: <$id@example.net>\r\n\r\nA fictional note.";
        $this->gateway->items = [['id' => $id, 'recipient' => 'studio@example.test', 'raw' => base64_encode($raw), 'checksum' => hash('sha256', $raw)]];
        app(ImportService::class)->sync();
    }

    private function vacation(array $changes = []): void
    {
        $this->putJson('/mail/'.$this->box->id.'/vacation', ['enabled' => true, 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => null,
            'subject' => 'Away this week', 'body' => "I am away.\nBack on Monday.", 'contacts_only' => false, 'timezone' => 'UTC', ...$changes])->assertOk();
    }

    public function test_a_scheduled_draft_is_locked_and_sends_exactly_once_when_due(): void
    {
        $draft = $this->draft();
        $this->postJson('/drafts/'.$draft->id.'/schedule', ['version' => 1, 'send_at' => now()->addHour()->toIso8601String()])
            ->assertOk()->assertJsonPath('status', 'scheduled');
        $this->putJson('/drafts/'.$draft->id, ['version' => 1, 'from_email' => 'studio@example.test', 'to' => ['friend@example.net'], 'cc' => [], 'bcc' => [], 'subject' => 'Changed', 'body' => ''])
            ->assertConflict();
        $this->postJson('/drafts/'.$draft->id.'/send', ['version' => 1])->assertConflict();
        $this->get('/mail/'.$this->box->id)->assertInertia(fn (Assert $page) => $page->where('counts.scheduled', 1)->where('counts.drafts', 0));

        $this->assertSame(0, app(AutoSender::class)->sendDueScheduled());
        $this->assertDatabaseCount('send_intents', 0);

        $this->travel(2)->hours();
        $this->assertSame(1, app(AutoSender::class)->sendDueScheduled());
        $this->assertSame(0, app(AutoSender::class)->sendDueScheduled());
        $this->assertDatabaseCount('send_intents', 1);
        $this->assertNull($draft->fresh()->schedule_error);
        $this->assertNotSame('scheduled', $draft->fresh()->status);
    }

    public function test_scheduling_rules_and_cancelling_return_an_editable_draft(): void
    {
        $draft = $this->draft();
        $this->postJson('/drafts/'.$draft->id.'/schedule', ['version' => 1, 'send_at' => now()->subMinute()->toIso8601String()])->assertUnprocessable();
        $this->postJson('/drafts/'.$draft->id.'/schedule', ['version' => 1, 'send_at' => now()->addYears(2)->toIso8601String()])->assertUnprocessable();
        $this->postJson('/drafts/'.$this->draft(['to' => []])->id.'/schedule', ['version' => 1, 'send_at' => now()->addHour()->toIso8601String()])->assertUnprocessable();
        $this->postJson('/drafts/'.$draft->id.'/schedule', ['version' => 9, 'send_at' => now()->addHour()->toIso8601String()])->assertConflict();

        $this->postJson('/drafts/'.$draft->id.'/schedule', ['version' => 1, 'send_at' => now()->addHour()->toIso8601String()])->assertOk();
        $this->deleteJson('/drafts/'.$draft->id.'/schedule')->assertOk()->assertJsonPath('status', 'draft')->assertJsonPath('send_at', null);
        $this->deleteJson('/drafts/'.$draft->id.'/schedule')->assertConflict();

        $other = User::factory()->create();
        $this->actingAs($other)->postJson('/drafts/'.$draft->id.'/schedule', ['version' => 1, 'send_at' => now()->addHour()->toIso8601String()])->assertForbidden();
    }

    public function test_a_due_send_whose_permission_was_revoked_keeps_the_draft_and_explains_why(): void
    {
        $draft = $this->draft(['status' => 'scheduled', 'send_at' => now()->subMinute()]);
        $this->box->users()->updateExistingPivot($this->user->id, ['can_send' => false]);

        $this->assertSame(0, app(AutoSender::class)->sendDueScheduled());
        $this->assertDatabaseCount('send_intents', 0);
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertStringContainsString('permission', (string) $draft->fresh()->schedule_error);
    }

    public function test_vacation_replies_once_per_sender_with_auto_submitted_headers_and_stays_out_of_drafts(): void
    {
        $this->vacation();
        $this->receive('first', "From: Sam <sam@example.net>\r\nTo: studio@example.test\r\nSubject: Lunch?");
        $this->assertSame(1, app(AutoSender::class)->sendPendingVacationReplies());

        $reply = VacationReply::firstOrFail();
        $this->assertSame('sent', $reply->status);
        $intent = SendIntent::firstOrFail();
        $this->assertSame(['sam@example.net'], $intent->payload['to']);
        $this->assertSame('Away this week', $intent->payload['subject']);
        $this->assertSame('auto-replied', $intent->payload['headers']['Auto-Submitted']);
        $this->assertSame('<first@example.net>', $intent->payload['headers']['In-Reply-To']);
        $this->assertStringContainsString('Back on Monday.', $intent->payload['text']);

        $this->receive('second', "From: Sam <sam@example.net>\r\nTo: studio@example.test\r\nSubject: Also");
        $this->assertDatabaseCount('vacation_replies', 1);

        $this->get('/mail/'.$this->box->id.'?folder=drafts')->assertInertia(fn (Assert $page) => $page
            ->has('drafts', 0)->where('vacation.subject', 'Away this week'));
    }

    public function test_vacation_skips_lists_automated_mail_no_reply_senders_spam_and_indirect_copies(): void
    {
        $this->vacation();
        $this->receive('list', "From: List <team@example.net>\r\nTo: studio@example.test\r\nList-Id: <team.example.net>\r\nSubject: [team] Notes");
        $this->receive('bulk', "From: News <news@example.net>\r\nTo: studio@example.test\r\nPrecedence: bulk\r\nSubject: Weekly");
        $this->receive('auto', "From: Bot <bot@example.net>\r\nTo: studio@example.test\r\nAuto-Submitted: auto-generated\r\nSubject: Report");
        $this->receive('noreply', "From: Shop <no-reply@example.net>\r\nTo: studio@example.test\r\nSubject: Receipt");
        $this->receive('bcc', "From: Ana <ana@example.net>\r\nTo: someone-else@example.net\r\nSubject: You were copied");
        $this->postJson('/mail/'.$this->box->id.'/blocked-senders', ['email' => 'blocked@example.net'])->assertCreated();
        $this->receive('spam', "From: Blocked <blocked@example.net>\r\nTo: studio@example.test\r\nSubject: Hello");

        $this->assertDatabaseCount('vacation_replies', 0);
    }

    public function test_contacts_only_ended_and_turned_off_vacations_do_not_reply(): void
    {
        $this->vacation(['contacts_only' => true]);
        $this->receive('stranger', "From: Lee <lee@example.net>\r\nTo: studio@example.test\r\nSubject: Hi");
        $this->assertDatabaseCount('vacation_replies', 0);
        Contact::create(['user_id' => $this->user->id, 'name' => 'Lee', 'email' => 'lee@example.net']);
        $this->receive('contact', "From: Lee <lee@example.net>\r\nTo: studio@example.test\r\nSubject: Hi again");
        $this->assertDatabaseCount('vacation_replies', 1);

        $this->vacation(['enabled' => false]);
        $this->assertSame(0, app(AutoSender::class)->sendPendingVacationReplies());
        $this->assertSame('skipped', VacationReply::firstOrFail()->status);
        $this->assertDatabaseCount('send_intents', 0);

        $this->vacation(['starts_on' => now()->subDays(10)->toDateString(), 'ends_on' => now()->subDays(2)->toDateString()]);
        $this->receive('late', "From: Kim <kim@example.net>\r\nTo: studio@example.test\r\nSubject: Hi");
        $this->assertDatabaseCount('vacation_replies', 1);
    }

    public function test_a_claimed_scheduled_draft_cannot_be_sent_or_edited_by_hand_and_recovers_when_interrupted(): void
    {
        $draft = $this->draft(['status' => 'sending_scheduled', 'send_at' => now()->subMinute()]);
        $this->postJson('/drafts/'.$draft->id.'/send', ['version' => 1])->assertConflict();
        $this->putJson('/drafts/'.$draft->id, ['version' => 1, 'from_email' => 'studio@example.test', 'to' => ['friend@example.net'], 'cc' => [], 'bcc' => [], 'subject' => 'Changed', 'body' => ''])
            ->assertConflict();
        $this->get('/mail/'.$this->box->id)->assertInertia(fn (Assert $page) => $page->where('counts.scheduled', 1)->where('counts.drafts', 0));

        $this->assertSame(0, app(AutoSender::class)->sendDueScheduled());
        $this->assertSame('sending_scheduled', $draft->fresh()->status);

        $this->travel(11)->minutes();
        $this->assertSame(0, app(AutoSender::class)->sendDueScheduled());
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertDatabaseCount('send_intents', 0);
    }

    public function test_a_vacation_reply_is_charged_to_the_mailbox_and_held_when_storage_is_full(): void
    {
        $this->vacation();
        $this->receive('first', "From: Sam <sam@example.net>\r\nTo: studio@example.test\r\nSubject: Lunch?");
        $before = $this->box->fresh()->used_bytes;
        $this->box->update(['quota_bytes' => $before]);

        $this->assertSame(0, app(AutoSender::class)->sendPendingVacationReplies());
        $this->assertSame('held', VacationReply::firstOrFail()->status);
        $this->assertSame($before, $this->box->fresh()->used_bytes);
        $this->assertDatabaseCount('drafts', 0);

        $this->box->update(['quota_bytes' => $before + 1048576]);
        $this->receive('second', "From: Lee <lee@example.net>\r\nTo: studio@example.test\r\nSubject: Hi");
        $this->assertSame(1, app(AutoSender::class)->sendPendingVacationReplies());
        $draft = Draft::where('kind', 'vacation')->firstOrFail();
        $this->assertGreaterThan(0, $draft->logical_bytes);
        $this->assertGreaterThan($before + $draft->logical_bytes, $this->box->fresh()->used_bytes);
    }

    public function test_vacation_settings_are_validated_and_limited_to_senders_of_the_mailbox(): void
    {
        $url = '/mail/'.$this->box->id.'/vacation';
        $base = ['enabled' => true, 'starts_on' => '2026-12-10', 'ends_on' => null, 'subject' => '', 'body' => 'Away.', 'contacts_only' => false, 'timezone' => 'Asia/Dhaka'];
        $this->putJson($url, [...$base, 'body' => ''])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->putJson($url, [...$base, 'ends_on' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->putJson($url, [...$base, 'subject' => "Away\r\nBcc: x@example.net"])->assertUnprocessable();
        $this->putJson($url, [...$base, 'timezone' => 'Mars/Base'])->assertUnprocessable();
        $this->putJson($url, ['enabled' => false, 'contacts_only' => false, 'timezone' => 'UTC'])->assertOk()->assertJsonPath('enabled', false);
        $this->putJson($url, $base)->assertOk()->assertJsonPath('timezone', 'Asia/Dhaka');
        $this->putJson($url, ['enabled' => false])->assertOk()->assertJsonPath('enabled', false)
            ->assertJsonPath('body', 'Away.')->assertJsonPath('timezone', 'Asia/Dhaka');

        $this->box->users()->updateExistingPivot($this->user->id, ['can_send' => false]);
        $this->putJson($url, $base)->assertForbidden();
    }
}
