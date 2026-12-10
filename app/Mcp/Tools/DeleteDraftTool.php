<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\Drafts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('delete-draft')]
#[Description('Permanently delete an unsent draft (status draft, held or scheduled). This cannot be undone. Delivery records of sent mail cannot be deleted.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class DeleteDraftTool extends MailTool
{
    public function __construct(private Drafts $drafts) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'draft_id' => $schema->string()->description('Draft id.')->required(),
        ];
    }

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate(['draft_id' => 'required|uuid']);
        $this->drafts->delete($user, $this->draft($user, $data['draft_id']));

        return Response::structured(['ok' => true, 'deleted' => $data['draft_id']]);
    }
}
