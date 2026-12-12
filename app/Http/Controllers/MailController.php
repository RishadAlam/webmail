<?php

namespace App\Http\Controllers;

use App\Exceptions\IngressNotConfigured;
use App\Models\Address;
use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\MailboxLabel;
use App\Models\MailboxVacation;
use App\Models\Message;
use App\Models\User;
use App\Services\AutoSender;
use App\Services\ImportService;
use App\Services\MailActions;
use App\Services\MailOrganization;
use App\Services\MailSearch;
use App\Services\MailShell;
use App\Services\SafeMail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use ZBateson\MailMimeParser\MailMimeParser;

class MailController extends Controller
{
    public function __construct(private MailOrganization $organization, private MailSearch $search, private MailShell $shell) {}

    public function index(Request $request, ?Mailbox $mailbox = null, ?string $thread = null): mixed
    {
        $boxes = $request->user()->mailboxes()->get();
        $mailbox ??= $boxes->first();
        if (! $mailbox) {
            return Inertia::render('mail', ['mailbox' => null, 'mailboxes' => [], 'messages' => [], 'thread' => null, 'drafts' => [], 'identities' => [], 'labels' => [], 'counts' => [], 'filters' => ['label' => null, 'category' => null], 'search_error' => null, 'pagination' => null, 'simulation' => config('webmail.provider') === 'mock']);
        }
        Gate::authorize('view', $mailbox);
        $this->shell->remember($request, $mailbox);
        $request->validate(['folder' => 'sometimes|in:'.implode(',', MailSearch::FOLDERS), 'q' => 'sometimes|nullable|string|max:200',
            'label' => 'sometimes|nullable|integer|min:1', 'category' => 'sometimes|nullable|in:'.implode(',', MailOrganization::CATEGORIES)]);
        $this->organization->resolveSnoozes($mailbox);
        $this->organization->retainLegacyLabels($mailbox);
        $labels = $this->organization->labels($mailbox);
        $label = $request->filled('label') ? $labels->firstWhere('id', $request->integer('label')) : null;
        abort_if($request->filled('label') && ! $label, 404);
        $category = $request->filled('category') ? $request->string('category')->toString() : null;
        $q = trim((string) $request->query('q', ''));
        $folder = $request->string('folder', $q !== '' || $label ? 'all' : 'inbox')->toString();
        $unread = $request->boolean('unread');
        $query = Message::where('mailbox_id', $mailbox->id);
        $searchError = null;
        try {
            $tokens = $this->search->parse($q);
            $searchFolder = collect($tokens)->firstWhere('operator', 'in')['value'] ?? null;
            if ($searchFolder !== null) {
                if ($request->has('folder') && $folder !== 'all' && $folder !== $searchFolder) {
                    throw new \InvalidArgumentException('The in: folder conflicts with the selected folder. Choose All mail or remove in:.');
                }
                $folder = $searchFolder;
            }
            $this->search->apply($query, $tokens);
        } catch (\InvalidArgumentException $error) {
            $searchError = $error->getMessage();
            $query->whereRaw('1 = 0');
        }
        $this->search->folder($query, $folder);
        if ($unread) {
            $query->where('is_read', false);
        }
        if ($label) {
            $query->whereJsonContains('labels', $label->name);
        }
        $preferences = $request->user()->preferences ?? [];
        $enabledCategories = MailOrganization::enabledCategories($preferences);
        $primaryCategories = ['primary', ...array_values(array_diff(MailOrganization::CATEGORIES, ['primary', ...$enabledCategories]))];
        $categoryCounts = [];
        if ($folder === 'inbox' && $q === '' && ! $label && $searchError === null && $enabledCategories !== []) {
            $categoryCounts = $this->categoryCounts($mailbox, $enabledCategories, $primaryCategories);
            $category ??= 'primary';
        }
        if ($category === 'primary') {
            $query->whereIn('category', $primaryCategories);
        } elseif ($category !== null) {
            $query->where('category', $category);
        }
        $matching = clone $query;
        $ranked = (clone $matching)->select('id')->selectRaw('row_number() over (partition by thread_id order by created_at desc, id desc) as thread_rank');
        $query->whereIn('id', DB::query()->fromSub($ranked, 'ranked')->where('thread_rank', 1)->select('id'));
        $pageSize = in_array($preferences['page_size'] ?? 30, [10, 30, 50, 100], true) ? ($preferences['page_size'] ?? 30) : 30;
        if ($folder === 'inbox') {
            match ($preferences['inbox_order'] ?? 'newest') {
                'unread' => $query->orderBy('is_read'),
                'starred' => $query->orderByDesc('starred'),
                'important' => $query->orderByDesc('important'),
                default => null,
            };
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($pageSize)->withQueryString();
        $conversation = null;
        if ($thread) {
            $threadPage = Message::where('mailbox_id', $mailbox->id)->where('thread_id', $thread)->orderByDesc('created_at')->orderByDesc('id')->paginate(30, ['*'], 'thread_page')->withQueryString();
            $items = $threadPage->getCollection()->reverse()->values();
            abort_if($items->isEmpty(), 404);
            Message::whereIn('id', $items->pluck('id'))->where('is_read', false)->update(['is_read' => true, 'version' => DB::raw('version + 1')]);
            $conversation = ['id' => $thread, 'subject' => $items->first()->subject,
                'messages' => $items->map(fn ($m) => [...$m->toArray(), 'is_read' => true, 'opened_unread' => ! $m->is_read, 'has_html' => (bool) $m->body_html]),
                'pagination' => ['total' => $threadPage->total(), 'older' => $threadPage->nextPageUrl(), 'newer' => $threadPage->previousPageUrl()]];
        }
        $drafts = Draft::where('user_id', $request->user()->id)->where('mailbox_id', $mailbox->id)->where('kind', 'message')->whereNotIn('status', ['accepted', 'delivered'])->orderByDesc('updated_at')->get();
        $counts = $this->shell->counts($mailbox, $request->user(), $drafts->whereNotIn('status', Draft::SCHEDULED)->count(), $drafts->whereIn('status', Draft::SCHEDULED)->count());
        $vacation = MailboxVacation::find($mailbox->id);

        $conversations = $this->conversations($mailbox, $matching, array_values(array_unique($page->getCollection()->map(fn (Message $message): string => (string) $message->thread_id)->all())), $folder);

        return Inertia::render('mail', ['mailbox' => $mailbox, 'mailboxes' => $boxes, 'messages' => $page->getCollection()->map(fn ($message) => [...$message->toArray(), 'body_text' => mb_substr($message->plainText(), 0, 240), ...$conversations[$message->thread_id]]), 'thread' => $conversation,
            'drafts' => $drafts, 'identities' => Address::where('mailbox_id', $mailbox->id)->where('active', true)->pluck('email'), 'counts' => $counts,
            'labels' => $labels->map->only(['id', 'name', 'color'])->values(), 'search_error' => $searchError,
            'filters' => ['folder' => $folder, 'q' => $q, 'unread' => $unread, 'page' => $page->currentPage(), 'label' => $label?->id, 'category' => $category],
            'category_counts' => $categoryCounts,
            'vacation' => $vacation?->activeNow() ? ['subject' => $vacation->subject, 'ends_on' => $vacation->ends_on?->toDateString()] : null,
            'pagination' => ['from' => $page->firstItem(), 'to' => $page->lastItem(), 'total' => $page->total(), 'next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
            'simulation' => config('webmail.provider') === 'mock', 'newest_message_id' => (int) Message::where('mailbox_id', $mailbox->id)->max('id')]);
    }

    public function html(Message $message, SafeMail $safe): mixed
    {
        Gate::authorize('view', Mailbox::findOrFail($message->mailbox_id));
        // Re-sanitize from the retained original so older mail also keeps its formatting.
        $source = null;
        try {
            $source = (new MailMimeParser)->parse((string) $message->raw_mime, false)->getHtmlContent();
        } catch (\Throwable) {
            $source = null;
        }
        $source ??= $message->body_html;
        $imagesHidden = $source !== null && stripos($source, '<img') !== false;
        $body = $source !== null ? $safe->display($source) : '<pre>'.e($message->body_text).'</pre>';

        return response('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
            .'<meta name="webmail-images" content="'.($imagesHidden ? 'hidden' : 'none').'">'
            .'<style>html{color-scheme:light}body{font:14px/1.5 Arial,Helvetica,sans-serif;color:#222;margin:0;padding:0 0 8px;overflow-wrap:anywhere;background:transparent}'
            .'pre{white-space:pre-wrap;font:inherit}a{color:#1155cc}blockquote{margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex}</style><body>'.$body.'</body></html>')
            ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox allow-same-origin allow-popups allow-popups-to-escape-sandbox; base-uri 'none'; form-action 'none'");
    }

    /**
     * List rows are conversations, like Gmail: each row acts on every message of its thread that the list matched.
     *
     * @param  Builder<Message>  $matching
     * @param  list<string>  $threadIds
     * @return array<string, array{thread_ids: list<int>, is_read: bool, thread_size: int, thread_participants: list<array{name: string, email: string, sent: bool}>}>
     */
    private function conversations(Mailbox $mailbox, Builder $matching, array $threadIds, string $folder): array
    {
        if ($threadIds === []) {
            return [];
        }
        $members = (clone $matching)->whereIn('thread_id', $threadIds)->get(['id', 'thread_id', 'is_read'])->groupBy('thread_id');
        $thread = Message::where('mailbox_id', $mailbox->id)->whereIn('thread_id', $threadIds);
        in_array($folder, ['trash', 'spam'], true) ? $thread->where('folder', $folder) : $thread->whereNotIn('folder', ['trash', 'spam']);
        $everyone = $thread->orderBy('created_at')->orderBy('id')->get(['thread_id', 'from_name', 'from_email', 'folder'])->groupBy('thread_id');
        $rows = [];
        foreach ($threadIds as $id) {
            $own = $members->get($id, collect());
            $all = $everyone->get($id, collect());
            $rows[$id] = [
                'thread_ids' => array_values($own->map(fn (Message $message): int => (int) $message->id)->all()),
                'is_read' => $own->every(fn ($message) => (bool) $message->is_read),
                'thread_size' => max(1, $all->count()),
                'thread_participants' => array_values($all->unique(fn (Message $message) => strtolower((string) $message->from_email))
                    ->map(fn (Message $message): array => ['name' => (string) $message->from_name, 'email' => (string) $message->from_email, 'sent' => $message->folder === 'sent'])
                    ->all()),
            ];
        }

        return $rows;
    }

    /**
     * Inbox tab counts. Turned-off categories count as Primary, like Gmail.
     *
     * @param  list<string>  $enabled
     * @param  list<string>  $primary
     * @return array<string, array{total: int, unread: int, senders: list<string>}>
     */
    private function categoryCounts(Mailbox $mailbox, array $enabled, array $primary): array
    {
        $inbox = Message::where('mailbox_id', $mailbox->id);
        $this->search->folder($inbox, 'inbox');
        $rows = (clone $inbox)->toBase()->selectRaw('category, count(*) as total, sum(case when is_read then 0 else 1 end) as unread')
            ->groupBy('category')->get()->keyBy('category');
        $counts = [];
        foreach (['primary', ...$enabled] as $key) {
            $members = $key === 'primary' ? $primary : [$key];
            $senders = $key === 'primary' ? [] : (clone $inbox)->where('category', $key)->where('is_read', false)
                ->orderByDesc('created_at')->limit(12)->get(['from_name', 'from_email'])
                ->map(fn ($message) => $message->from_name ?: $message->from_email)->unique()->take(3)->values()->all();
            $counts[$key] = [
                'total' => (int) collect($members)->sum(fn ($member) => $rows[$member]->total ?? 0),
                'unread' => (int) collect($members)->sum(fn ($member) => $rows[$member]->unread ?? 0),
                'senders' => array_values($senders),
            ];
        }

        return $counts;
    }

    public function original(Request $request, Message $message): mixed
    {
        Gate::authorize('view', Mailbox::findOrFail($message->mailbox_id));
        DB::table('audit_events')->insert(['user_id' => $request->user()->id, 'action' => 'message.exported', 'target' => (string) $message->id, 'created_at' => now(), 'updated_at' => now()]);

        return response($message->raw_mime)->header('Content-Type', 'message/rfc822')
            ->header('Content-Disposition', 'attachment; filename="message-'.$message->id.'.eml"')
            ->header('X-Content-Type-Options', 'nosniff')->header('Cache-Control', 'private, no-store');
    }

    public function mutate(Request $request, Mailbox $mailbox): mixed
    {
        Gate::authorize('view', $mailbox);
        $data = $request->validate(['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer|distinct',
            'action' => 'required|in:archive,inbox,trash,spam,read,unread,star,unstar,label,remove-label,important,unimportant,snooze,unsnooze,category',
            'label' => ['nullable', 'string', 'max:32', 'regex:/\A[^\p{C}]+\z/u'], 'label_id' => 'nullable|integer|min:1',
            'category' => 'required_if:action,category|in:'.implode(',', MailOrganization::CATEGORIES),
            'snoozed_until' => 'required_if:action,snooze|date|after:now|before_or_equal:'.now()->addYear()->toIso8601String()]);
        $id = app(MailActions::class)->apply($request->user(), $mailbox, $data);

        return response()->json(['operation' => $id]);
    }

    public function undo(Request $request, string $operation): mixed
    {
        DB::transaction(function () use ($request, $operation) {
            $op = DB::table('mail_operations')->where('id', $operation)->where('user_id', $request->user()->id)->lockForUpdate()->first();
            abort_unless($op !== null, 404);
            if ($op->undone) {
                return;
            }
            $states = json_decode($op->before, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($states)) {
                throw new \RuntimeException('Invalid operation snapshot.');
            }
            $mailboxes = [];
            foreach (collect($states)->pluck('mailbox_id')->unique()->sort() as $mailboxId) {
                $mailbox = Mailbox::whereKey($mailboxId)->lockForUpdate()->firstOrFail();
                Gate::forUser(User::whereKey($request->user()->id)->firstOrFail())->authorize('view', $mailbox);
                $this->organization->resolveSnoozes($mailbox);
                $mailboxes[] = $mailbox;
            }
            foreach ($states as $state) {
                $message = Message::whereKey($state['id'])->where('mailbox_id', $state['mailbox_id'])->lockForUpdate()->first();
                abort_unless($message !== null, 409, 'This message no longer exists. Undo is no longer safe.');
                abort_unless($message->version === $state['version'] + 1, 409, 'This message changed again. Undo is no longer safe.');
                foreach ($state['_labels'] ?? [] as $label) {
                    abort_unless(MailboxLabel::where('mailbox_id', $state['mailbox_id'])->whereKey($label['id'])->where('name', $label['name'])->exists(), 409, 'A label changed. Undo is no longer safe.');
                }
                foreach ($state['labels'] ?? [] as $name) {
                    abort_unless(MailboxLabel::where('mailbox_id', $state['mailbox_id'])->where('name', $name)->exists(), 409, 'A label no longer exists. Undo is no longer safe.');
                }
                unset($state['_labels']);
                $message->update([...$state, 'version' => $message->version + 1]);
            }
            foreach ($mailboxes as $mailbox) {
                $this->organization->resolveSnoozes($mailbox);
            }
            DB::table('mail_operations')->where('id', $operation)->update(['undone' => true]);
        });

        return response()->json(['ok' => true]);
    }

    public function preferences(Request $request): mixed
    {
        $data = $request->validate(['theme' => 'sometimes|in:light,dark,system', 'density' => 'sometimes|in:comfortable,compact', 'pane' => 'sometimes|in:none,right', 'collapsed' => 'sometimes|boolean', 'swipe_left' => 'sometimes|in:archive,read,none', 'swipe_right' => 'sometimes|in:archive,read,none']);
        $preferences = DB::transaction(function () use ($request, $data) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $user->forceFill(['preferences' => [...($user->preferences ?? []), ...$data]])->save();

            return $user->preferences;
        });

        return response()->json($preferences);
    }

    public function sync(Request $request, ImportService $importer): mixed
    {
        $data = $request->validate(['mailbox_id' => 'sometimes|nullable|integer|min:1', 'since' => 'sometimes|nullable|integer|min:0']);
        try {
            $result = $importer->sync();
        } catch (IngressNotConfigured) {
            return response()->json(['message' => "Receiving isn't connected yet. An administrator can connect it in Administration → Connections."], 503);
        } catch (\Throwable $error) {
            report($error);

            return response()->json(['message' => 'New mail could not be checked. Try again in a few minutes.'], 503);
        } finally {
            app(AutoSender::class)->runAfterResponse();
        }

        return response()->json([...$result, ...$this->arrivals($request, $data), 'checked_at' => now()->toIso8601String(), 'simulated' => config('webmail.provider') === 'mock']);
    }

    /**
     * New inbox mail since the newest message the page has seen. The Worker's wake-up usually imports
     * mail seconds after it arrives, so this call's own import count is no sign of new mail.
     *
     * @param  array{mailbox_id?: int|null, since?: int|null}  $data
     * @return array{newest?: int, new?: int}
     */
    private function arrivals(Request $request, array $data): array
    {
        $mailbox = isset($data['mailbox_id']) ? Mailbox::find($data['mailbox_id']) : null;
        if (! $mailbox || ! $request->user()->can('view', $mailbox)) {
            return [];
        }
        $newest = (int) Message::where('mailbox_id', $mailbox->id)->max('id');
        $since = $data['since'] ?? null;

        return ['newest' => $newest, 'new' => $since === null ? 0
            : Message::where('mailbox_id', $mailbox->id)->where('id', '>', $since)->where('folder', 'inbox')->count()];
    }
}
