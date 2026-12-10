<?php

namespace App\Mcp\Tools;

use App\Models\Mailbox;
use App\Models\Message;
use App\Models\User;
use App\Services\Drafts;
use App\Services\MailOrganization;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-mailboxes')]
#[Description('List the mailboxes this account can open: id, name, address, whether it can send from each, its sender addresses, labels and unread Inbox count. Call this first to get mailbox ids.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListMailboxesTool extends MailTool
{
    public function __construct(private Drafts $drafts, private MailOrganization $organization) {}

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $mailboxes = $user->mailboxes()->orderBy('name')->get()->map(function (Mailbox $mailbox): array {
            /** @var object{can_send: bool|int} $membership */
            $membership = $mailbox->getRelation('pivot');
            $canSend = (bool) $membership->can_send;

            return [
                'id' => $mailbox->id,
                'name' => $mailbox->name,
                'email' => $mailbox->email,
                'can_send' => $canSend,
                'sender_addresses' => $canSend ? $this->drafts->identities($mailbox) : [],
                'labels' => $this->organization->labels($mailbox)->pluck('name')->values()->all(),
                'unread_inbox' => Message::where('mailbox_id', $mailbox->id)->where('folder', 'inbox')->where('is_read', false)->count(),
            ];
        })->values()->all();

        return Response::structured(['mailboxes' => $mailboxes]);
    }
}
