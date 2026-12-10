<?php

namespace App\Mcp\Tools;

use App\Mcp\MailPresenter;
use App\Models\User;
use App\Services\Drafts;
use App\Services\McpApps;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('create-draft')]
#[Description('Save a new draft in a mailbox the account can send from. For a reply, reply-all or forward, pass reply_to_message_id: recipients, subject, threading and the quoted original are filled in, and the body you give goes above the quote. The body is plain text; blank lines separate paragraphs. Nothing is sent: show the draft to the person, then use send-draft.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreateDraftTool extends MailTool
{
    public function __construct(private Drafts $drafts, private McpApps $apps) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'mailbox_id' => $schema->integer()->description('Mailbox id from list-mailboxes.')->required(),
            'to' => $schema->array()->items($schema->string())->max(20)->description('Recipient addresses. For replies, omit to use the original sender.'),
            'cc' => $schema->array()->items($schema->string())->max(20)->description('Cc addresses.'),
            'bcc' => $schema->array()->items($schema->string())->max(20)->description('Bcc addresses.'),
            'subject' => $schema->string()->max(998)->description('Subject. For replies, omit to use "Re: " plus the original subject.'),
            'body' => $schema->string()->max(100000)->description('Plain-text body.'),
            'from_email' => $schema->string()->description('Sender address from list-mailboxes sender_addresses. Defaults to the first one.'),
            'reply_to_message_id' => $schema->integer()->description('Message id to reply to or forward.'),
            'mode' => $schema->string()->enum(['reply', 'reply-all', 'forward'])->description('With reply_to_message_id. Defaults to reply.'),
        ];
    }

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'mailbox_id' => 'required|integer',
            'to' => 'nullable|array|max:20', 'to.*' => 'email:rfc|max:254',
            'cc' => 'nullable|array|max:20', 'cc.*' => 'email:rfc|max:254',
            'bcc' => 'nullable|array|max:20', 'bcc.*' => 'email:rfc|max:254',
            'subject' => ['nullable', 'string', 'max:998', 'not_regex:/[\r\n]/'],
            'body' => 'nullable|string|max:100000',
            'from_email' => 'nullable|email:rfc',
            'reply_to_message_id' => 'nullable|integer',
            'mode' => 'nullable|in:reply,reply-all,forward',
        ]);
        if (isset($data['mode']) && ! isset($data['reply_to_message_id'])) {
            return Response::error('mode needs reply_to_message_id.');
        }
        $mailbox = $this->mailbox($user, $data['mailbox_id'], 'send');
        $overrides = array_filter([
            'to' => isset($data['to']) ? array_values($data['to']) : null,
            'cc' => isset($data['cc']) ? array_values($data['cc']) : null,
            'bcc' => isset($data['bcc']) ? array_values($data['bcc']) : null,
            'subject' => $data['subject'] ?? null,
            'from_email' => isset($data['from_email']) ? strtolower($data['from_email']) : null,
        ], fn (mixed $value): bool => $value !== null);
        $body = trim((string) ($data['body'] ?? ''));
        $lead = $body !== '' ? MailPresenter::bodyHtml($body) : null;
        if ($lead !== null && strlen($lead) > MailPresenter::BODY_BYTES) {
            return Response::error(MailPresenter::BODY_TOO_LONG);
        }
        $draft = $this->drafts->create($user, $mailbox, [
            'reply_to' => $data['reply_to_message_id'] ?? null,
            'mode' => isset($data['reply_to_message_id']) ? ($data['mode'] ?? 'reply') : null,
        ], $lead, $overrides);
        $this->apps->audit($user, 'mcp.draft_created', $this->clientId($user), 'draft:'.$draft->id);

        return Response::structured(['notice' => MailPresenter::DRAFT_NOTICE, 'draft' => MailPresenter::draft($draft), 'next' => 'Show the person the recipients, subject and body. Send only after they confirm, with send-draft and this version.']);
    }
}
