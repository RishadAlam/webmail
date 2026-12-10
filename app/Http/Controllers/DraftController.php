<?php

namespace App\Http\Controllers;

use App\Models\Address;
use App\Models\Draft;
use App\Models\Mailbox;
use App\Services\DeliveryService;
use App\Services\Drafts;
use App\Services\MailAttachments;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DraftController extends Controller
{
    public function show(Request $request, Draft $draft): mixed
    {
        $this->authorizeDraft($request, $draft);

        return response()->json(app(MailAttachments::class)->draftResponse($draft));
    }

    public function create(Request $request, Mailbox $mailbox, Drafts $drafts): mixed
    {
        Gate::authorize('send', $mailbox);
        $request->validate(['reply_to' => 'nullable|integer', 'mode' => 'nullable|in:reply,reply-all,forward', 'copy_failed' => 'nullable|uuid']);
        $draft = $drafts->create($request->user(), $mailbox, [
            'reply_to' => $request->reply_to ? $request->integer('reply_to') : null,
            'mode' => $request->mode,
            'copy_failed' => $request->filled('copy_failed') ? $request->string('copy_failed')->toString() : null,
        ]);

        return response()->json(app(MailAttachments::class)->draftResponse($draft), 201);
    }

    public function update(Request $request, Draft $draft, Drafts $drafts): mixed
    {
        $this->authorizeDraft($request, $draft);
        $data = $request->validate(['version' => 'required|integer|min:1', 'from_email' => 'required|email:rfc', 'to' => 'present|array|max:20', 'cc' => 'present|array|max:20', 'bcc' => 'present|array|max:20', 'to.*' => 'email:rfc|max:254', 'cc.*' => 'email:rfc|max:254', 'bcc.*' => 'email:rfc|max:254', 'subject' => ['present', 'nullable', 'string', 'max:998', 'not_regex:/[\r\n]/'], 'body' => 'present|nullable|string|max:262144']);

        return response()->json(app(MailAttachments::class)->draftResponse($drafts->update($request->user(), $draft, $data)));
    }

    public function delete(Request $request, Draft $draft, Drafts $drafts): mixed
    {
        $drafts->delete($request->user(), $draft);

        return response()->json(['ok' => true]);
    }

    public function send(Request $request, Draft $draft, DeliveryService $delivery): mixed
    {
        $this->authorizeDraft($request, $draft);
        $data = $request->validate(['version' => 'required|integer|min:1']);
        abort_if(in_array($draft->status, Draft::SCHEDULED, true), 409, 'This message is scheduled. Cancel the scheduled send first.');
        $result = $delivery->send($request->user(), $draft, $data['version']);

        return response()->json($result, $result['status'] === 'held' ? 422 : 200);
    }

    public function schedule(Request $request, Draft $draft): mixed
    {
        $this->authorizeDraft($request, $draft);
        $data = $request->validate([
            'version' => 'required|integer|min:1',
            'send_at' => 'required|date|after:'.now()->addMinute()->toIso8601String().'|before_or_equal:'.now()->addYear()->toIso8601String(),
        ], ['send_at.after' => 'Choose a time at least two minutes from now.', 'send_at.before_or_equal' => 'Choose a time within the next year.']);
        abort_unless($draft->kind === 'message', 409, 'This message cannot be scheduled.');
        $recipients = [...$draft->to, ...$draft->cc, ...$draft->bcc];
        validator(['to' => $draft->to, 'recipients' => $recipients], ['to' => 'required|array|min:1|max:20', 'recipients' => 'array|max:20', 'recipients.*' => 'required|email:rfc|max:254'],
            ['to.required' => 'Add at least one recipient before scheduling.', 'to.min' => 'Add at least one recipient before scheduling.'])->validate();
        abort_unless(Address::where('mailbox_id', $draft->mailbox_id)->where('email', $draft->from_email)->where('active', true)->exists(), 403, 'This sender identity is not authorized.');
        $saved = DB::transaction(function () use ($draft, $data) {
            $current = Draft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($current->status, ['draft', 'held'], true), 409, 'This draft can no longer be scheduled.');
            abort_unless($current->version === $data['version'], 409, 'The draft changed. Reload its saved version before scheduling.');
            $current->update(['status' => 'scheduled', 'send_at' => Carbon::parse($data['send_at'])->utc(), 'schedule_error' => null]);

            return $current;
        });

        return response()->json($saved);
    }

    public function unschedule(Request $request, Draft $draft): mixed
    {
        $this->authorizeDraft($request, $draft);
        $saved = DB::transaction(function () use ($draft) {
            $current = Draft::whereKey($draft->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->status === 'scheduled', 409, 'This message is no longer scheduled. It may already have been sent.');
            $current->update(['status' => 'draft', 'send_at' => null, 'schedule_error' => null]);

            return $current;
        });

        return response()->json($saved);
    }

    private function authorizeDraft(Request $request, Draft $draft): void
    {
        app(Drafts::class)->authorize($request->user(), $draft);
    }
}
