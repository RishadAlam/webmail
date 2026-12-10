<?php

namespace App\Services;

use App\Models\Draft;
use App\Models\Message;
use App\Support\MessageId;
use ZBateson\MailMimeParser\Header\IHeader;
use ZBateson\MailMimeParser\IMessage;

class MailThreads
{
    private const MAX_REFERENCES = 20;

    /**
     * The IDs a message replies to, most specific first: In-Reply-To, then References from newest to oldest.
     *
     * @return list<string>
     */
    public function referencedIds(IMessage $mime): array
    {
        $ids = [...$this->ids($mime->getHeader('In-Reply-To')), ...array_reverse($this->ids($mime->getHeader('References')))];

        return array_slice(array_values(array_unique(array_filter(array_map(MessageId::normalize(...), $ids)))), 0, self::MAX_REFERENCES);
    }

    /**
     * Replies to our own mail carry the provider's Message-ID, and some clients set only References, so every referenced ID is tried.
     *
     * @param  list<string>  $references
     */
    public function parent(int $mailboxId, array $references, ?int $before = null): ?Message
    {
        if ($references === []) {
            return null;
        }
        $variants = array_merge(...array_map(MessageId::variants(...), $references));
        $candidates = Message::where('mailbox_id', $mailboxId)
            ->where(fn ($query) => $query->whereIn('message_id', $variants)->orWhereIn('provider_message_id', $variants))
            ->when($before !== null, fn ($query) => $query->where('id', '<', $before))
            ->get(['id', 'thread_id', 'message_id', 'provider_message_id']);
        foreach ($references as $reference) {
            $match = $candidates->first(fn (Message $message): bool => MessageId::normalize($message->message_id) === $reference
                || MessageId::normalize($message->provider_message_id) === $reference);
            if ($match) {
                return $match;
            }
        }

        return null;
    }

    /** The References header for a reply: earlier IDs of its conversation, ending with the message it answers. */
    public function referencesHeader(Draft $draft): ?string
    {
        $inReplyTo = MessageId::normalize($draft->in_reply_to);
        if ($inReplyTo === null) {
            return null;
        }
        $earlier = $draft->thread_id === null ? [] : Message::where('mailbox_id', $draft->mailbox_id)->where('thread_id', $draft->thread_id)
            ->orderBy('created_at')->orderBy('id')->get(['message_id', 'provider_message_id'])
            ->map(fn (Message $message): ?string => MessageId::normalize($message->provider_message_id ?? $message->message_id))
            ->filter()->reject(fn (string $id): bool => $id === $inReplyTo)->values()->all();

        return implode(' ', [...array_slice(array_values(array_unique($earlier)), -(self::MAX_REFERENCES - 1)), $inReplyTo]);
    }

    /** @return list<string> */
    private function ids(?IHeader $header): array
    {
        return $header === null ? [] : array_values(array_filter(array_map(fn ($part): string => (string) $part->getValue(), $header->getParts())));
    }
}
