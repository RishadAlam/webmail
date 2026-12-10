<?php

namespace App\Mcp\Tools;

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

#[Name('delete-draft')]
#[Description('Permanently delete an unsent draft (status draft or held). Scheduled sends are cancelled in WebMail. This cannot be undone. Delivery records of sent mail cannot be deleted.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteDraftTool extends MailTool
{
    public function __construct(private Drafts $drafts, private McpApps $apps) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->string()->description('Draft id.')->required(),
        ];
    }

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate(['draft_id' => 'required|uuid']);
        $draft = $this->draft($user, $data['draft_id']);
        if (! in_array($draft->status, ['draft', 'held'], true)) {
            return Response::error('Only unsent drafts can be deleted here. Cancel a scheduled send in WebMail.');
        }
        $this->drafts->delete($user, $draft);
        $this->apps->audit($user, 'mcp.draft_deleted', $this->clientId($user), 'draft:'.$draft->id);

        return Response::structured(['ok' => true, 'deleted' => $data['draft_id']]);
    }
}
