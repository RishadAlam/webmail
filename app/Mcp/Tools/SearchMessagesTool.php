<?php

namespace App\Mcp\Tools;

use App\Mcp\MailPresenter;
use App\Models\Message;
use App\Models\User;
use App\Services\MailOrganization;
use App\Services\MailSearch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search-messages')]
#[Description('List or search messages in a mailbox, newest first. The query uses WebMail search: plain words, "quoted phrases", from:, to:, subject:, in:, is:unread, is:starred, has:attachment, before:YYYY-MM-DD, after:YYYY-MM-DD and label:. Terms combine with AND. Drafts are not here: use list-drafts. Returns summaries with a short snippet; use read-thread or read-message for full text.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class SearchMessagesTool extends MailTool
{
    // Drafts and scheduled sends live in the drafts table; list-drafts reads them.
    public const FOLDERS = ['inbox', 'starred', 'important', 'snoozed', 'sent', 'archive', 'spam', 'trash', 'all'];

    public function __construct(private MailSearch $search, private MailOrganization $organization) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'mailbox_id' => $schema->integer()->description('Mailbox id from list-mailboxes.')->required(),
            'query' => $schema->string()->description('Search text, at most 200 characters. Leave empty to list a folder.'),
            'folder' => $schema->string()->enum(self::FOLDERS)->description('Folder to list. Defaults to inbox, or all when a query is given.'),
            'label' => $schema->string()->description('Only messages with this label name.'),
            'unread_only' => $schema->boolean()->description('Only unread messages.')->default(false),
            'page' => $schema->integer()->min(1)->description('Page number, from 1.')->default(1),
            'per_page' => $schema->integer()->min(1)->max(50)->description('Results per page, 1 to 50.')->default(20),
        ];
    }

    protected function perform(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'mailbox_id' => 'required|integer',
            'query' => 'nullable|string|max:200',
            'folder' => 'nullable|in:'.implode(',', self::FOLDERS),
            'label' => 'nullable|string|max:32',
            'unread_only' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1|max:10000',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        $mailbox = $this->mailbox($user, $data['mailbox_id']);
        $this->organization->resolveSnoozes($mailbox);
        $q = trim((string) ($data['query'] ?? ''));
        $folder = $data['folder'] ?? ($q !== '' ? 'all' : 'inbox');
        $query = Message::where('mailbox_id', $mailbox->id);
        try {
            $tokens = $this->search->parse($q);
            $searchFolder = collect($tokens)->firstWhere('operator', 'in')['value'] ?? null;
            if ($searchFolder !== null && ! in_array($searchFolder, self::FOLDERS, true)) {
                return Response::error('Drafts and scheduled sends are not messages. Use list-drafts.');
            }
            if ($searchFolder !== null) {
                if (isset($data['folder']) && $folder !== 'all' && $folder !== $searchFolder) {
                    return Response::error('The in: folder conflicts with the folder argument. Use folder "all" or remove in:.');
                }
                $folder = $searchFolder;
            }
            $this->search->apply($query, $tokens);
        } catch (\InvalidArgumentException $error) {
            return Response::error($error->getMessage());
        }
        $this->search->folder($query, $folder);
        if (! empty($data['unread_only'])) {
            $query->where('is_read', false);
        }
        if (isset($data['label']) && $data['label'] !== '') {
            $this->organization->retainLegacyLabels($mailbox);
            $wanted = mb_strtolower($data['label']);
            $label = $this->organization->labels($mailbox)->first(fn ($item) => mb_strtolower($item->name) === $wanted);
            if (! $label) {
                return Response::error('This mailbox has no label with that name. list-mailboxes shows its labels.');
            }
            $query->whereJsonContains('labels', $label->name);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($data['per_page'] ?? 20, ['*'], 'page', $data['page'] ?? 1);

        return Response::structured([
            'mailbox_id' => $mailbox->id,
            'folder' => $folder,
            'page' => $page->currentPage(),
            'total' => $page->total(),
            'has_more' => $page->hasMorePages(),
            'notice' => MailPresenter::UNTRUSTED_NOTICE,
            'messages' => $page->getCollection()->map(fn (Message $message): array => MailPresenter::summary($message))->values()->all(),
        ]);
    }
}
