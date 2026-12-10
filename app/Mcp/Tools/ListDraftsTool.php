<?php

namespace App\Mcp\Tools;

use App\Mcp\MailPresenter;
use App\Models\Draft;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-drafts')]
#[Description('List this account\'s unsent drafts in a mailbox, most recently changed first, with recipients, subject, plain-text body and version. Status is draft, held (sending paused by quota), scheduled, failed, queued or uncertain.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListDraftsTool extends MailTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'mailbox_id' => $schema->integer()->description('Mailbox id from list-mailboxes.')->required(),
            'limit' => $schema->integer()->min(1)->max(50)->description('How many drafts, 1 to 50.')->default(20),
        ];
    }

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate(['mailbox_id' => 'required|integer', 'limit' => 'nullable|integer|min:1|max:50']);
        $mailbox = $this->mailbox($user, $data['mailbox_id']);
        $drafts = Draft::where('user_id', $user->id)->where('mailbox_id', $mailbox->id)->where('kind', 'message')
            ->whereNotIn('status', ['accepted', 'delivered'])->orderByDesc('updated_at')->limit($data['limit'] ?? 20)->get();

        return Response::structured(['mailbox_id' => $mailbox->id, 'notice' => MailPresenter::DRAFT_NOTICE, 'drafts' => $drafts->map(fn (Draft $draft): array => MailPresenter::draft($draft))->values()->all()]);
    }
}
