<?php

namespace App\Services;

use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use Illuminate\Http\Request;

class MailShell
{
    public function __construct(private MailOrganization $organization, private MailSearch $search) {}

    public function remember(Request $request, Mailbox $mailbox): void
    {
        $request->session()->put($this->sessionKey($request->user()), $mailbox->id);
    }

    /** @return array<string, int> */
    public function counts(Mailbox $mailbox, User $user, ?int $draftCount = null, ?int $scheduledCount = null): array
    {
        $counts = Message::where('mailbox_id', $mailbox->id)->selectRaw('folder, count(*) as total')->groupBy('folder')->pluck('total', 'folder')->map(fn ($total) => (int) $total)->all();
        $counts['unread'] = Message::where('mailbox_id', $mailbox->id)->where('folder', 'inbox')->where('is_read', false)->count();
        foreach (['all', 'starred', 'important', 'snoozed'] as $view) {
            $query = Message::where('mailbox_id', $mailbox->id);
            $this->search->folder($query, $view);
            $counts[$view] = $query->count();
        }
        $drafts = Draft::where('user_id', $user->id)->where('mailbox_id', $mailbox->id)->where('kind', 'message');
        $counts['drafts'] = $draftCount ?? (clone $drafts)->whereNotIn('status', ['accepted', 'delivered', ...Draft::SCHEDULED])->count();
        $counts['scheduled'] = $scheduledCount ?? (clone $drafts)->whereIn('status', Draft::SCHEDULED)->count();

        return $counts;
    }

    /** @return array<string, mixed>|null */
    public function data(Request $request): ?array
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }
        $boxes = $user->mailboxes()->get();
        $routeMailbox = $request->route('mailbox');
        $preferred = $routeMailbox instanceof Mailbox ? $routeMailbox->id : $request->session()->get($this->sessionKey($user));
        $mailbox = $boxes->firstWhere('id', $preferred) ?? $boxes->first();
        if (! $mailbox) {
            return ['mailbox' => null, 'mailboxes' => [], 'counts' => [], 'labels' => [], 'simulation' => config('webmail.provider') === 'mock'];
        }

        return [
            'mailbox' => $mailbox->only(['id', 'name', 'email', 'used_bytes', 'quota_bytes']),
            'mailboxes' => $boxes->map->only(['id', 'name', 'email', 'used_bytes', 'quota_bytes'])->values(),
            'counts' => $this->counts($mailbox, $user),
            'labels' => $this->organization->labels($mailbox)->map->only(['id', 'name', 'color'])->values(),
            'simulation' => config('webmail.provider') === 'mock',
        ];
    }

    private function sessionKey(User $user): string
    {
        return 'mail.last_mailbox.'.$user->id;
    }
}
