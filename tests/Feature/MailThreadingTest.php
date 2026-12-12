<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\SendIntent;
use App\Models\User;
use App\Providers\Mail\FakeIngressGateway;
use App\Providers\Mail\IngressGateway;
use App\Services\ImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MailThreadingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Mailbox $box;

    private FakeIngressGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webmail.provider' => 'mock', 'webmail.domain' => 'example.test']);
        $this->user = User::factory()->create(['email' => 'studio-owner@example.test']);
        $this->box = Mailbox::create(['name' => 'Fictional studio', 'email' => 'studio@example.test']);
        $this->box->users()->attach($this->user, ['can_send' => true]);
        Address::create(['mailbox_id' => $this->box->id, 'email' => 'studio@example.test', 'active' => true]);
        $this->gateway = new FakeIngressGateway;
        $this->app->instance(IngressGateway::class, $this->gateway);
        $this->actingAs($this->user);
    }

    private function receive(string $id, string $headers): Message
    {
        $raw = "From: Partner <partner@example.net>\r\nTo: studio@example.test\r\nSubject: Re: Featuring the plugin\r\nMessage-ID: <$id@example.net>\r\n$headers\r\n\r\nA fictional reply.";
        $this->gateway->items = [['id' => $id, 'recipient' => 'studio@example.test', 'raw' => base64_encode($raw), 'checksum' => hash('sha256', $raw)]];
        app(ImportService::class)->sync();

        return Message::where('message_id', "<$id@example.net>")->firstOrFail();
    }

    private function stored(array $changes): Message
    {
        return Message::create(['mailbox_id' => $this->box->id, 'from_email' => 'partner@example.net', 'to' => ['studio@example.test'], 'cc' => [],
            'subject' => 'Featuring the plugin', 'body_text' => 'Fictional.', 'raw_mime' => 'Subject: Featuring the plugin', ...$changes]);
    }

    public function test_a_reply_to_sent_mail_joins_its_conversation_through_the_provider_message_id(): void
    {
        $this->stored(['thread_id' => 'conversation', 'folder' => 'sent', 'message_id' => '<intent@example.test>', 'provider_message_id' => '<0106-ses@amazonses.example>']);

        $reply = $this->receive('reply-1', 'In-Reply-To: <0106-ses@amazonses.example>');

        $this->assertSame('conversation', $reply->thread_id);
        $this->assertSame('<reply-1@example.net>', $reply->message_id);
    }

    public function test_references_find_the_conversation_when_in_reply_to_is_unknown(): void
    {
        $this->stored(['thread_id' => 'conversation', 'message_id' => 'original@example.net']);

        $reply = $this->receive('reply-2', "In-Reply-To: <unknown@amazonses.example>\r\nReferences: <original@example.net> <unknown@amazonses.example>");

        $this->assertSame('conversation', $reply->thread_id);
    }

    public function test_unrelated_mail_starts_a_new_conversation(): void
    {
        $this->stored(['thread_id' => 'conversation', 'message_id' => '<original@example.net>']);

        $this->assertNotSame('conversation', $this->receive('fresh', 'In-Reply-To: <elsewhere@example.org>')->thread_id);
    }

    public function test_replies_are_sent_with_bracketed_in_reply_to_and_the_conversation_references(): void
    {
        $this->stored(['thread_id' => 'conversation', 'message_id' => 'original@example.net']);
        $this->stored(['thread_id' => 'conversation', 'folder' => 'sent', 'message_id' => '<intent@example.test>', 'provider_message_id' => '<0106-ses@amazonses.example>']);
        $answered = $this->stored(['thread_id' => 'conversation', 'message_id' => 'latest@example.net']);
        $this->postJson('/mail/'.$this->box->id.'/drafts', ['reply_to' => $answered->id, 'mode' => 'reply'])->assertCreated();
        $draft = Draft::firstOrFail();
        $this->assertSame('<latest@example.net>', $draft->in_reply_to);

        $this->postJson('/drafts/'.$draft->id.'/send', ['version' => 1])->assertOk();

        $headers = SendIntent::firstOrFail()->payload['headers'];
        $this->assertSame('<latest@example.net>', $headers['In-Reply-To']);
        $this->assertSame('<original@example.net> <0106-ses@amazonses.example> <latest@example.net>', $headers['References']);
    }

    public function test_migration_rejoins_conversations_split_before_this_fix(): void
    {
        $this->stored(['thread_id' => 'first', 'message_id' => 'original@example.net']);
        $this->stored(['thread_id' => 'first', 'folder' => 'sent', 'message_id' => '<intent@example.test>', 'provider_message_id' => '<0106-ses@amazonses.example>']);
        $split = $this->stored(['thread_id' => 'second', 'message_id' => 'reply@example.net',
            'raw_mime' => "Message-ID: <reply@example.net>\r\nIn-Reply-To: <0106-ses@amazonses.example>\r\nReferences: <original@example.net> <0106-ses@amazonses.example>\r\nSubject: Re: Featuring the plugin\r\n\r\nFictional."]);
        $answer = $this->stored(['thread_id' => 'second', 'folder' => 'sent', 'message_id' => '<answer@example.test>']);
        $draft = Draft::create(['user_id' => $this->user->id, 'mailbox_id' => $this->box->id, 'from_email' => 'studio@example.test', 'thread_id' => 'second',
            'to' => [], 'cc' => [], 'bcc' => [], 'subject' => 'Re: Featuring the plugin', 'body' => '<p>x</p>']);
        $other = $this->stored(['thread_id' => 'unrelated', 'message_id' => 'other@example.net']);

        (require database_path('migrations/2026_12_10_000003_rejoin_split_reply_threads.php'))->up();

        $this->assertSame('first', $split->fresh()->thread_id);
        $this->assertSame('first', $answer->fresh()->thread_id);
        $this->assertSame('first', $draft->fresh()->thread_id);
        $this->assertSame('unrelated', $other->fresh()->thread_id);
        $this->assertSame('<reply@example.net>', $split->fresh()->message_id);
        $this->assertSame(1, DB::table('messages')->where('thread_id', 'first')->where('message_id', '<original@example.net>')->count());
        $this->assertNotNull(Crypt::decryptString(DB::table('messages')->where('id', $split->id)->value('raw_mime')));
    }

    public function test_the_inbox_lists_one_row_per_conversation_that_acts_on_its_matching_messages(): void
    {
        $first = $this->stored(['thread_id' => 'conversation', 'from_name' => 'Partner Desk', 'is_read' => true, 'created_at' => now()->subDays(3)]);
        $this->stored(['thread_id' => 'conversation', 'folder' => 'sent', 'from_email' => 'studio@example.test', 'created_at' => now()->subDays(2)]);
        $latest = $this->stored(['thread_id' => 'conversation', 'from_name' => 'Partner Desk', 'is_read' => false, 'created_at' => now()->subDay()]);
        $this->stored(['thread_id' => 'conversation', 'folder' => 'trash', 'created_at' => now()]);
        $other = $this->stored(['thread_id' => 'unrelated', 'from_email' => 'other@example.org', 'is_read' => true, 'created_at' => now()->subDays(4)]);

        $this->get('/mail/'.$this->box->id.'?folder=inbox')->assertInertia(fn (Assert $page) => $page
            ->has('messages', 2)->where('pagination.total', 2)
            ->where('messages.0.id', $latest->id)->where('messages.0.thread_ids', [$first->id, $latest->id])
            ->where('messages.0.is_read', false)->where('messages.0.thread_size', 3)
            ->where('messages.0.thread_participants.0.email', 'partner@example.net')
            ->where('messages.0.thread_participants.1.sent', true)->has('messages.0.thread_participants', 2)
            ->where('messages.1.id', $other->id)->where('messages.1.thread_ids', [$other->id])->where('messages.1.thread_size', 1));

        $this->get('/mail/'.$this->box->id.'/thread/conversation?folder=inbox')->assertInertia(fn (Assert $page) => $page
            ->where('thread.messages.0.opened_unread', false)->where('thread.messages.2.opened_unread', true)
            ->where('thread.messages.2.is_read', true));
    }

    public function test_a_conversation_row_shows_its_newest_message_by_date_not_by_id(): void
    {
        $newest = $this->stored(['thread_id' => 'conversation', 'subject' => 'Newest', 'created_at' => now()]);
        $this->stored(['thread_id' => 'conversation', 'subject' => 'Imported late', 'created_at' => now()->subDay()]);

        $this->get('/mail/'.$this->box->id.'?folder=inbox')->assertInertia(fn (Assert $page) => $page
            ->has('messages', 1)->where('messages.0.id', $newest->id)->where('messages.0.thread_size', 2));
    }
}
