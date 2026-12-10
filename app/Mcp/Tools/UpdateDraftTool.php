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

#[Name('update-draft')]
#[Description('Change an editable draft. Pass its current version from list-drafts or create-draft; it fails if the draft changed since. Fields you omit stay as they are. A new body replaces the whole body, including any quoted original and signature. Returns the new version.')]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class UpdateDraftTool extends MailTool
{
    public function __construct(private Drafts $drafts, private McpApps $apps) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->string()->description('Draft id.')->required(),
            'version' => $schema->integer()->min(1)->description('The draft version you last read.')->required(),
            'to' => $schema->array()->items($schema->string())->max(20)->description('Replaces the recipients.'),
            'cc' => $schema->array()->items($schema->string())->max(20)->description('Replaces the Cc addresses.'),
            'bcc' => $schema->array()->items($schema->string())->max(20)->description('Replaces the Bcc addresses.'),
            'subject' => $schema->string()->max(998)->description('New subject.'),
            'body' => $schema->string()->max(100000)->description('New plain-text body. Replaces the whole body.'),
            'from_email' => $schema->string()->description('Sender address from list-mailboxes sender_addresses.'),
        ];
    }

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'draft_id' => 'required|uuid',
            'version' => 'required|integer|min:1',
            'to' => 'nullable|array|max:20', 'to.*' => 'email:rfc|max:254',
            'cc' => 'nullable|array|max:20', 'cc.*' => 'email:rfc|max:254',
            'bcc' => 'nullable|array|max:20', 'bcc.*' => 'email:rfc|max:254',
            'subject' => ['nullable', 'string', 'max:998', 'not_regex:/[\r\n]/'],
            'body' => 'nullable|string|max:100000',
            'from_email' => 'nullable|email:rfc',
        ]);
        $draft = $this->draft($user, $data['draft_id']);
        $body = isset($data['body']) ? MailPresenter::bodyHtml($data['body']) : null;
        if ($body !== null && strlen($body) > MailPresenter::BODY_BYTES) {
            return Response::error(MailPresenter::BODY_TOO_LONG);
        }
        $saved = $this->drafts->update($user, $draft, [
            'version' => (int) $data['version'],
            'from_email' => isset($data['from_email']) ? strtolower($data['from_email']) : $draft->from_email,
            'to' => isset($data['to']) ? array_values($data['to']) : $draft->to,
            'cc' => isset($data['cc']) ? array_values($data['cc']) : $draft->cc,
            'bcc' => isset($data['bcc']) ? array_values($data['bcc']) : $draft->bcc,
            'subject' => $data['subject'] ?? $draft->subject,
            'body' => $body ?? $draft->body,
        ]);

        $this->apps->audit($user, 'mcp.draft_updated', $this->clientId($user), 'draft:'.$saved->id);

        return Response::structured(['notice' => MailPresenter::DRAFT_NOTICE, 'draft' => MailPresenter::draft($saved)]);
    }
}
