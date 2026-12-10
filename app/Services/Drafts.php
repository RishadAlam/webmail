<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Draft;
use App\Models\DraftAttachment;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use App\Support\MessageId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class Drafts
{
    public const MAX_EDITABLE = 100;

    /**
     * @param  array{reply_to?: int|null, mode?: string|null, copy_failed?: string|null}  $options
     * @param  array{from_email?: string, to?: list<string>, cc?: list<string>, bcc?: list<string>, subject?: string}  $overrides
     */
    public function create(User $user, Mailbox $mailbox, array $options = [], ?string $leadHtml = null, array $overrides = []): Draft
    {
        Gate::forUser($user)->authorize('send', $mailbox);
        $identities = $this->identities($mailbox);
        abort_if($identities === [], 403, 'This mailbox has no authorized sender identity.');
        $fields = ['user_id' => $user->id, 'mailbox_id' => $mailbox->id, 'from_email' => $identities[0], 'to' => [], 'cc' => [], 'bcc' => [], 'subject' => '', 'body' => ''];
        $mode = $options['mode'] ?? null;
        if (! empty($options['reply_to'])) {
            $message = Message::where('mailbox_id', $mailbox->id)->whereKey($options['reply_to'])->firstOrFail();
            $forward = $mode === 'forward';
            $fields['subject'] = ($forward ? 'Fwd: ' : (preg_match('/^Re:/i', $message->subject) ? '' : 'Re: ')).$message->subject;
            $self = $this->normalizeAddresses($identities);
            $replyTo = $this->normalizeAddresses($message->reply_to ?: [$message->from_email], $self);
            // Replying to one's own Sent message should target its original
            // audience, not another active alias of the same mailbox.
            if (! $replyTo) {
                $replyTo = $this->normalizeAddresses($message->to, $self);
            }
            $fields['to'] = $forward ? [] : $replyTo;
            if ($mode === 'reply-all') {
                $fields['cc'] = $this->normalizeAddresses([...$message->to, ...$message->cc], [...$self, ...$replyTo, strtolower($message->from_email)]);
            }
            $fields['body'] = '<p></p><blockquote><p>'.e($message->from_name ?: $message->from_email).' wrote:</p><p>'.nl2br(e($message->body_text)).'</p></blockquote>';
            if ($forward && $message->has_attachments) {
                $fields['body'] = '<p>Attachments are not included in this forwarded message. Download them from the original message and attach supported files before sending.</p>'.$fields['body'];
            }
            if (! $forward) {
                $fields['thread_id'] = $message->thread_id;
                $fields['in_reply_to'] = MessageId::normalize($message->provider_message_id ?? $message->message_id);
            }
        }

        if (! empty($options['copy_failed'])) {
            $failed = Draft::whereKey($options['copy_failed'])->where('user_id', $user->id)->where('mailbox_id', $mailbox->id)->where('status', 'failed')->firstOrFail();
            $fields = [...$fields, ...$failed->only(['to', 'cc', 'bcc', 'subject', 'body', 'in_reply_to', 'thread_id'])];
        } else {
            $signature = app(MailWriting::class)->signature($user->id)['body'];
            if ($signature !== '') {
                $fields['body'] = '<p></p><p>'.nl2br(e($signature)).'</p>'.$fields['body'];
            }
        }
        if ($leadHtml !== null) {
            $fields['body'] = $leadHtml.$fields['body'];
        }
        abort_if(isset($overrides['from_email']) && ! in_array($overrides['from_email'], $identities, true), 403, 'Sender not authorized.');
        $fields = [...$fields, ...$overrides];
        $this->validateContent($fields);
        $copyAttachmentsFrom = isset($failed) ? $failed->id : null;

        return DB::transaction(function () use ($mailbox, $fields, $copyAttachmentsFrom) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            $box = Mailbox::whereKey($mailbox->id)->lockForUpdate()->firstOrFail();
            abort_if(Draft::where('mailbox_id', $box->id)->whereIn('status', ['draft', 'held'])->count() >= self::MAX_EDITABLE, 422, 'This mailbox has 100 editable drafts. Remove unused drafts before creating another.');
            $copies = $copyAttachmentsFrom !== null ? DraftAttachment::where('draft_id', $copyAttachmentsFrom)->get() : collect();
            $bytes = 1024 + strlen(json_encode($fields, JSON_THROW_ON_ERROR)) + $copies->sum('logical_bytes');
            abort_if(! app(StorageBudget::class)->permits($bytes) || $box->used_bytes + $bytes > $box->quota_bytes || Mailbox::sum('used_bytes') + $bytes > config('webmail.organization_bytes'), 422, 'Mailbox storage is full. Remove unused drafts before creating another.');
            $box->increment('used_bytes', $bytes);
            $draft = Draft::create([...$fields, 'logical_bytes' => $bytes]);
            foreach ($copies as $file) {
                DraftAttachment::create([...$file->only(['name', 'type', 'size', 'logical_bytes', 'content']), 'draft_id' => $draft->id]);
            }
            if ($copies->isNotEmpty()) {
                app(DraftMime::class)->render($draft);
            }

            return $draft;
        }, 3);
    }

    /** @param array{version: int, from_email: string, to: list<string>, cc: list<string>, bcc: list<string>, subject: string|null, body: string|null} $data */
    public function update(User $user, Draft $draft, array $data): Draft
    {
        $this->authorize($user, $draft);
        $data['subject'] ??= '';
        $data['body'] ??= '';
        $this->validateContent($data);
        abort_unless(Address::where('mailbox_id', $draft->mailbox_id)->where('email', $data['from_email'])->where('active', true)->exists(), 403, 'Sender not authorized.');

        return DB::transaction(function () use ($draft, $data) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            $current = Draft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            abort_if(in_array($current->status, Draft::SCHEDULED, true), 409, 'This message is scheduled. Cancel the scheduled send to edit it.');
            abort_unless(in_array($current->status, ['draft', 'held']), 409, 'A send intent already exists. This draft is retained for reference and cannot be resent.');
            abort_unless($current->version === $data['version'], 409, 'Another tab saved this draft. Your unsaved changes are still open; copy them before reloading.');
            $attachmentBytes = (int) DraftAttachment::where('draft_id', $current->id)->sum('logical_bytes');
            if ($attachmentBytes > 0) {
                app(DraftMime::class)->render((clone $current)->fill($data));
            }
            $bytes = 1024 + strlen($data['body']) + strlen(json_encode($data, JSON_THROW_ON_ERROR)) + $attachmentBytes;
            $box = Mailbox::whereKey($draft->mailbox_id)->lockForUpdate()->firstOrFail();
            abort_if(! app(StorageBudget::class)->permits($bytes) || $box->used_bytes + $bytes - $current->logical_bytes > $box->quota_bytes || Mailbox::sum('used_bytes') + $bytes - $current->logical_bytes > config('webmail.organization_bytes'), 422, 'Mailbox storage is full. Keep this editor open and ask an administrator for help.');
            $box->increment('used_bytes', $bytes - $current->logical_bytes);
            $current->update([...$data, 'version' => $current->version + 1, 'logical_bytes' => $bytes, 'status' => 'draft']);

            return $current;
        }, 3);
    }

    /** @param list<string> $deletable */
    public function delete(User $user, Draft $draft, array $deletable = ['draft', 'held', 'scheduled'], string $refusal = 'Delivery records cannot be discarded.'): void
    {
        $this->authorize($user, $draft);
        DB::transaction(function () use ($draft, $deletable, $refusal) {
            DB::table('quota_lock')->where('id', 1)->lockForUpdate()->first();
            $current = Draft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($current->status, $deletable, true), 409, $refusal);
            Mailbox::whereKey($current->mailbox_id)->decrement('used_bytes', $current->logical_bytes);
            $current->delete();
        });
    }

    public function authorize(User $user, Draft $draft): void
    {
        abort_unless($draft->user_id === $user->id, 403);
        Gate::forUser($user)->authorize('send', Mailbox::findOrFail($draft->mailbox_id));
    }

    /** @return list<string> */
    public function identities(Mailbox $mailbox): array
    {
        return array_values(Address::where('mailbox_id', $mailbox->id)->where('active', true)->orderBy('id')->pluck('email')->all());
    }

    /**
     * @param  list<string>  $addresses
     * @param  list<string>  $exclude
     * @return list<string>
     */
    private function normalizeAddresses(array $addresses, array $exclude = []): array
    {
        return array_values(array_diff(array_unique(array_map(fn ($email) => strtolower(trim($email)), $addresses)), $exclude));
    }

    /** @param array<string, mixed> $fields */
    private function validateContent(array $fields): void
    {
        validator([...$fields, 'recipients' => [...$fields['to'], ...$fields['cc'], ...$fields['bcc']]], [
            'recipients' => 'array|max:20', 'recipients.*' => 'required|email:rfc|max:254',
            'subject' => ['present', 'string', 'max:998', 'not_regex:/[\r\n]/'],
            'body' => 'present|string|max:262144',
        ], ['recipients.max' => 'This pilot supports at most 20 recipients across To, Cc and Bcc. No recipients were removed; choose a smaller audience.',
            'body.max' => 'The quoted message is too large for an editable draft. Start a new message with a shorter excerpt; the original is retained.'])->validate();
        abort_if(strlen($fields['body']) > config('webmail.max_mime_bytes'), 422, 'The draft text exceeds the 256 KiB editing limit. Shorten it; the original message and any saved draft are retained.');
    }
}
