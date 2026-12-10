<?php

use App\Services\MailThreads;
use App\Support\MessageId;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use ZBateson\MailMimeParser\MailMimeParser;

// Replies used to be threaded only by a bracketless In-Reply-To, so answers to sent mail and References-only replies started new conversations.
return new class extends Migration
{
    /** @var array<string, string> */
    private array $merged = [];

    public function up(): void
    {
        $threads = app(MailThreads::class);
        $parser = new MailMimeParser;
        foreach (DB::table('messages')->distinct()->orderBy('mailbox_id')->pluck('mailbox_id') as $mailboxId) {
            $this->merged = [];
            DB::table('messages')->where('mailbox_id', $mailboxId)->orderBy('id')->select(['id', 'thread_id', 'folder', 'message_id', 'raw_mime'])
                ->chunkById(100, function ($messages) use ($threads, $parser, $mailboxId) {
                    foreach ($messages as $message) {
                        $normalized = MessageId::normalize($message->message_id);
                        if ($normalized !== null && $normalized !== $message->message_id) {
                            DB::table('messages')->where('id', $message->id)->update(['message_id' => $normalized]);
                        }
                        if ($message->folder === 'sent' || $message->raw_mime === null) {
                            continue;
                        }
                        try {
                            $mime = $parser->parse(Crypt::decryptString($message->raw_mime), false);
                        } catch (Throwable) {
                            continue;
                        }
                        $parent = $threads->parent((int) $mailboxId, $threads->referencedIds($mime), (int) $message->id);
                        if ($parent === null) {
                            continue;
                        }
                        $from = $this->resolve((string) $message->thread_id);
                        $to = $this->resolve((string) $parent->thread_id);
                        if ($from !== $to) {
                            $this->merged[$from] = $to;
                        }
                    }
                });
            foreach (array_keys($this->merged) as $thread) {
                $target = $this->resolve($thread);
                DB::table('messages')->where('mailbox_id', $mailboxId)->where('thread_id', $thread)->update(['thread_id' => $target]);
                DB::table('drafts')->where('mailbox_id', $mailboxId)->where('thread_id', $thread)->update(['thread_id' => $target]);
            }
        }
    }

    public function down(): void {}

    private function resolve(string $thread): string
    {
        while (isset($this->merged[$thread])) {
            $thread = $this->merged[$thread];
        }

        return $thread;
    }
};
