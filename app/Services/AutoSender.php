<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\MailboxVacation;
use App\Models\Message;
use App\Models\SendIntent;
use App\Models\User;
use App\Models\VacationReply;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Sends what is due without a person present: scheduled drafts and vacation replies.
 * Each item is claimed in a transaction before any provider call, so a second runner
 * skips it, and an interrupted item is reported rather than sent again.
 */
class AutoSender
{
    public const BATCH = 10;

    /** Request paths stop starting new sends after this many seconds; the cron picks up the rest. */
    public const REQUEST_BUDGET_SECONDS = 20;

    private float $deadline = INF;

    public function __construct(private DeliveryService $delivery) {}

    /** @return array{scheduled: int, vacation: int} */
    public function run(?float $budgetSeconds = null): array
    {
        $this->deadline = $budgetSeconds === null ? INF : microtime(true) + $budgetSeconds;

        return ['scheduled' => $this->sendDueScheduled(), 'vacation' => $this->sendPendingVacationReplies()];
    }

    /** For request paths: runs after the response is sent, and a failure never reaches the caller. */
    public function runAfterResponse(): void
    {
        app()->terminating(function () {
            try {
                $this->run(self::REQUEST_BUDGET_SECONDS);
            } catch (\Throwable $error) {
                report($error);
            }
        });
    }

    public function sendDueScheduled(int $limit = self::BATCH): int
    {
        $this->recoverInterruptedScheduled();
        $sent = 0;
        $due = Draft::where('status', 'scheduled')->where('send_at', '<=', now())->orderBy('send_at')->limit($limit)->pluck('id');
        foreach ($due as $id) {
            if (microtime(true) >= $this->deadline) {
                break;
            }
            $draft = DB::transaction(function () use ($id) {
                $draft = Draft::whereKey($id)->lockForUpdate()->first();
                if (! $draft || $draft->status !== 'scheduled' || ! $draft->send_at || $draft->send_at->isFuture()) {
                    return null;
                }
                // The claimed status blocks editing, rescheduling and manual sends until an outcome is written.
                $draft->update(['status' => 'sending_scheduled', 'schedule_error' => 'The scheduled send was interrupted. Review this draft and send it again.']);

                return $draft;
            });
            if (! $draft) {
                continue;
            }
            [$outcome, $error] = $this->attempt($draft, true);
            // A send refused before any intent was created leaves the draft editable again.
            Draft::whereKey($id)->where('status', 'sending_scheduled')->update(['status' => 'draft']);
            Draft::whereKey($id)->update(['schedule_error' => $outcome === 'sent' ? null : $error]);
            $sent += $outcome === 'sent' ? 1 : 0;
        }

        return $sent;
    }

    public function sendPendingVacationReplies(int $limit = self::BATCH): int
    {
        VacationReply::where('status', 'processing')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'failed', 'error' => 'Interrupted before an outcome was recorded. It was not sent again.']);
        $sent = $this->resumeQueuedVacationReplies();
        foreach (VacationReply::where('status', 'pending')->orderBy('id')->limit($limit)->pluck('id') as $id) {
            if (microtime(true) >= $this->deadline) {
                break;
            }
            $reply = DB::transaction(function () use ($id) {
                $reply = VacationReply::whereKey($id)->lockForUpdate()->first();
                if (! $reply || $reply->status !== 'pending') {
                    return null;
                }
                $reply->update(['status' => 'processing']);

                return $reply;
            });
            if (! $reply) {
                continue;
            }
            [$status, $error, $draftId] = $this->vacationReply($reply);
            $reply->update(['status' => $status, 'error' => $error, 'draft_id' => $draftId]);
            $sent += $status === 'sent' ? 1 : 0;
        }

        return $sent;
    }

    /** A claimed draft whose run stopped before any send intent existed goes back to Drafts. */
    private function recoverInterruptedScheduled(): void
    {
        Draft::where('status', 'sending_scheduled')->where('updated_at', '<', now()->subMinutes(10))
            ->whereNotIn('id', SendIntent::select('draft_id'))->update(['status' => 'draft']);
    }

    /** Replies paused by the sending allowance after their intent was saved are resumed for a day, never re-created. */
    private function resumeQueuedVacationReplies(): int
    {
        $sent = 0;
        foreach (VacationReply::where('status', 'queued')->whereNotNull('draft_id')->orderBy('id')->limit(self::BATCH)->get() as $reply) {
            if (microtime(true) >= $this->deadline) {
                break;
            }
            if ($reply->created_at?->lt(now()->subDay())) {
                $reply->update(['status' => 'failed', 'error' => 'The sending allowance stayed unavailable for a day. This reply was not sent.']);

                continue;
            }
            $draft = Draft::find($reply->draft_id);
            $user = $draft ? User::find($draft->user_id) : null;
            if (! $draft || ! $user) {
                $reply->update(['status' => 'failed', 'error' => 'The saved reply is no longer available.']);

                continue;
            }
            [$outcome, $error] = $this->outcome(fn () => $this->delivery->resume($user, $draft));
            $reply->update(['status' => $outcome, 'error' => $error]);
            $sent += $outcome === 'sent' ? 1 : 0;
        }

        return $sent;
    }

    /** @return array{0: string, 1: string|null, 2: string|null} */
    private function vacationReply(VacationReply $reply): array
    {
        $vacation = MailboxVacation::find($reply->mailbox_id);
        if (! $vacation || ! $vacation->activeNow()) {
            return ['skipped', 'The vacation responder was turned off before this reply was sent.', null];
        }
        $box = Mailbox::find($reply->mailbox_id);
        $original = $reply->message_id ? Message::find($reply->message_id) : null;
        $from = $box ? Address::where('mailbox_id', $box->id)->where('active', true)->orderByRaw('case when email = ? then 0 else 1 end', [$box->email])->value('email') : null;
        if (! $box || ! $from) {
            return ['failed', 'This mailbox has no active sending address.', null];
        }
        if (! $reply->user_id) {
            return ['failed', 'The person who turned on the vacation responder no longer has an account.', null];
        }
        $subject = trim((string) $vacation->subject) !== '' ? (string) $vacation->subject : 'Re: '.($original->subject ?? '');
        $fields = ['user_id' => $reply->user_id, 'mailbox_id' => $box->id, 'kind' => 'vacation', 'from_email' => $from,
            'to' => [$reply->sender_email], 'cc' => [], 'bcc' => [], 'subject' => mb_substr($subject, 0, 998),
            'body' => '<p>'.nl2br(e((string) $vacation->body)).'</p>', 'thread_id' => $original?->thread_id,
            'in_reply_to' => $original?->message_id ? '<'.trim($original->message_id, '<>').'>' : null];
        // The retained reply is charged to the mailbox like any saved draft, even if sending later pauses.
        $draft = DB::transaction(function () use ($box, $fields) {
            $bytes = 1024 + strlen($fields['body']) + strlen(json_encode($fields, JSON_THROW_ON_ERROR));
            $locked = Mailbox::whereKey($box->id)->lockForUpdate()->firstOrFail();
            if (! app(StorageBudget::class)->permits($bytes) || $locked->used_bytes + $bytes > $locked->quota_bytes
                || Mailbox::sum('used_bytes') + $bytes > config('webmail.organization_bytes')) {
                return null;
            }
            $locked->increment('used_bytes', $bytes);

            return Draft::create([...$fields, 'logical_bytes' => $bytes]);
        });
        if (! $draft) {
            return ['held', 'Sending paused: mailbox storage is full, so the reply was not saved or sent.', null];
        }
        [$outcome, $error] = $this->attempt($draft, false);

        return [$outcome, $error, $draft->id];
    }

    /** @return array{0: string, 1: string|null} */
    private function attempt(Draft $draft, bool $scheduledClaim): array
    {
        $user = User::find($draft->user_id);
        if (! $user) {
            return ['failed', 'The account that set this up no longer exists.'];
        }

        return $this->outcome(fn () => $this->delivery->send($user, $draft->fresh() ?? $draft, $draft->version, $scheduledClaim));
    }

    /**
     * Keeps provider acceptance, pauses and uncertainty apart: only an accepted or delivered message counts as sent.
     *
     * @param  callable(): array<array-key, mixed>  $send
     * @return array{0: string, 1: string|null}
     */
    private function outcome(callable $send): array
    {
        try {
            $result = $send();
            $error = isset($result['error']) ? (string) $result['error'] : null;

            return match ($result['status']) {
                'accepted', 'delivered', 'partially_delivered', 'dispatching' => ['sent', null],
                'held' => ['held', $error ?? 'Sending paused: the shared allowance is unavailable.'],
                'queued' => ['queued', 'Waiting for the sending allowance. Nothing was sent yet.'],
                'uncertain' => ['uncertain', 'Delivery status uncertain. It will not be sent again automatically.'],
                default => ['failed', $error ?? 'The provider refused this message.'],
            };
        } catch (AuthorizationException) {
            return ['failed', 'Your account no longer has permission to send from this mailbox.'];
        } catch (HttpExceptionInterface $error) {
            return ['failed', $error->getMessage() ?: 'This message could not be sent.'];
        } catch (ValidationException $error) {
            return ['failed', $error->getMessage()];
        } catch (\Throwable $error) {
            report($error);

            return ['failed', 'This message could not be sent because of a server error. It was not retried.'];
        }
    }
}
