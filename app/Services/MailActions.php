<?php

namespace App\Services;

use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class MailActions
{
    public const ACTIONS = ['archive', 'inbox', 'trash', 'spam', 'read', 'unread', 'star', 'unstar', 'label', 'remove-label', 'important', 'unimportant', 'snooze', 'unsnooze', 'category'];

    public function __construct(private MailOrganization $organization) {}

    /** @param  array<string, mixed>  $data */
    public function apply(User $user, Mailbox $mailbox, array $data): string
    {
        Gate::forUser($user)->authorize('view', $mailbox);
        $id = (string) Str::uuid();
        DB::transaction(function () use ($user, $mailbox, $data, $id) {
            $lockedMailbox = Mailbox::whereKey($mailbox->id)->lockForUpdate()->firstOrFail();
            Gate::forUser(User::whereKey($user->id)->firstOrFail())->authorize('view', $lockedMailbox);
            if ($data['action'] !== 'unsnooze') {
                $this->organization->resolveSnoozes($mailbox);
            }
            $this->organization->retainLegacyLabels($mailbox);
            $label = in_array($data['action'], ['label', 'remove-label'], true) ? $this->organization->actionLabel($mailbox, $data) : null;
            $catalog = $this->organization->labels($mailbox)->keyBy('name');
            $messages = Message::where('mailbox_id', $mailbox->id)->whereIn('id', $data['ids'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($messages->count() === count($data['ids']), 403);
            $before = [];
            foreach ($messages as $message) {
                abort_if($data['action'] === 'snooze' && ! in_array($message->folder, ['inbox', 'archive', 'snoozed'], true), 422, 'Snooze only messages in Inbox, Archive, or Snoozed. Move received mail out of Spam or Trash first.');
                abort_if($data['action'] === 'unsnooze' && $message->folder !== 'snoozed', 422, 'Choose only snoozed messages to return to the Inbox.');
                $before[] = [...$message->only(['id', 'mailbox_id', 'folder', 'is_read', 'starred', 'important', 'snoozed_until', 'category', 'labels', 'version']),
                    '_labels' => array_map(fn ($name) => ['id' => $catalog[$name]->id, 'name' => $name], $message->labels ?? [])];
                $changes = match ($data['action']) {
                    'read', 'unread' => ['is_read' => $data['action'] === 'read'],
                    'star', 'unstar' => ['starred' => $data['action'] === 'star'],
                    'important', 'unimportant' => ['important' => $data['action'] === 'important'],
                    'label' => ['labels' => array_values(array_unique([...($message->labels ?? []), $label->name]))],
                    'remove-label' => ['labels' => array_values(array_filter($message->labels ?? [], fn ($name) => $name !== $label->name))],
                    'category' => ['category' => $data['category']],
                    'snooze' => ['folder' => 'snoozed', 'snoozed_until' => Carbon::parse($data['snoozed_until'])->utc()],
                    'unsnooze' => ['folder' => 'inbox', 'snoozed_until' => null],
                    default => ['folder' => $data['action'], 'snoozed_until' => null],
                };
                $message->update([...$changes, 'version' => $message->version + 1]);
            }
            $this->organization->resolveSnoozes($mailbox);
            DB::table('mail_operations')->insert(['id' => $id, 'user_id' => $user->id, 'before' => json_encode($before), 'created_at' => now(), 'updated_at' => now()]);
        });

        return $id;
    }
}
