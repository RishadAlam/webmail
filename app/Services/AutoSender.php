<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Draft;
use App\Models\Mailbox;
use App\Models\MailboxVacation;
use App\Models\Message;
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

    public function __construct(private DeliveryService $delivery) {}

    /** @return array{scheduled: int, vacation: int} */
    public function run(): array
    {
        return ['scheduled' => $this->sendDueScheduled(), 'vacation' => $this->sendPendingVacationReplies()];
    }

    /** For request paths: due sends are retried on the next run, so a failure here never fails the caller. */
    public function runQuietly(): void
    {
        try {
            $this->run();
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public function sendDueScheduled(int $limit = self::BATCH): int
    {
        $sent = 0;
        $due = Draft::where('status', 'scheduled')->where('send_at', '<=', now())->orderBy('send_at')->limit($limit)->pluck('id');
        foreach ($due as $id) {
            $draft = DB::transaction(function () use ($id) {
                $draft = Draft::whereKey($id)->lockForUpdate()->first();
                if (! $draft || $draft->status !== 'scheduled' || ! $draft->send_at || $draft->send_at->isFuture()) {
                    return null;
                }
                // Left in place only if the process stops before the outcome below is written.
                $draft->update(['status' => 'draft', 'send_at' => null, 'schedule_error' => 'The scheduled send was interrupted. Review this draft and send it again.']);

                return $draft;
            });
            if (! $draft) {
                continue;
            }
            $error = $this->attempt($draft);
            Draft::whereKey($id)->update(['schedule_error' => $error]);
            $sent += $error === null ? 1 : 0;
        }

        return $sent;
    }

    public function sendPendingVacationReplies(int $limit = self::BATCH): int
    {
        VacationReply::where('status', 'processing')->where('updated_at', '<', now()->subMinutes(10))
            ->update(['status' => 'failed', 'error' => 'Interrupted before an outcome was recorded. It was not sent again.']);
        $sent = 0;
        foreach (VacationReply::where('status', 'pending')->orderBy('id')->limit($limit)->pluck('id') as $id) {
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
        $draft = Draft::create(['user_id' => $reply->user_id, 'mailbox_id' => $box->id, 'kind' => 'vacation', 'from_email' => $from,
            'to' => [$reply->sender_email], 'cc' => [], 'bcc' => [], 'subject' => mb_substr($subject, 0, 998),
            'body' => '<p>'.nl2br(e((string) $vacation->body)).'</p>', 'thread_id' => $original?->thread_id,
            'in_reply_to' => $original?->message_id ? '<'.trim($original->message_id, '<>').'>' : null]);
        $error = $this->attempt($draft);

        $status = match (true) {
            $error === null => 'sent',
            str_starts_with($error, 'Sending paused') => 'held',
            str_starts_with($error, 'Delivery status uncertain') => 'uncertain',
            default => 'failed',
        };

        return [$status, $error, $draft->id];
    }

    /** Returns null when the provider accepted the message (or it is safely pending), otherwise the reason. */
    private function attempt(Draft $draft): ?string
    {
        $user = User::find($draft->user_id);
        try {
            if (! $user) {
                return 'The account that set this up no longer exists.';
            }
            $result = $this->delivery->send($user, $draft->fresh() ?? $draft, $draft->version);
            if ($result['status'] === 'held') {
                return (string) ($result['error'] ?? 'Sending paused: the shared allowance is unavailable.');
            }

            return match ($result['status']) {
                'failed', 'bounced' => (string) ($result['error'] ?? 'The provider refused this message.'),
                'uncertain' => 'Delivery status uncertain. It will not be sent again automatically.',
                default => null,
            };
        } catch (AuthorizationException) {
            return 'Your account no longer has permission to send from this mailbox.';
        } catch (HttpExceptionInterface $error) {
            return $error->getMessage() ?: 'This message could not be sent.';
        } catch (ValidationException $error) {
            return $error->getMessage();
        } catch (\Throwable $error) {
            report($error);

            return 'This message could not be sent because of a server error. It was not retried.';
        }
    }
}
