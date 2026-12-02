<?php

namespace App\Services;

use App\Models\Address;
use App\Models\Contact;
use App\Models\Mailbox;
use App\Models\MailboxVacation;
use App\Models\Message;
use App\Models\VacationReply;
use Illuminate\Support\Carbon;
use ZBateson\MailMimeParser\IMessage;

/**
 * Decides, inside the import transaction, whether an incoming message earns a vacation reply.
 * The reply itself is sent later by AutoSender, so an import never waits on the provider.
 *
 * @see https://www.rfc-editor.org/rfc/rfc3834 Recommendations for automatic responses to electronic mail
 */
class VacationResponder
{
    public const REPLY_INTERVAL_DAYS = 4;

    public const DAILY_LIMIT = 25;

    private const NO_REPLY_SENDERS = '/^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounces?|notifications?)([._+-]|$)/';

    public function consider(Mailbox $box, Message $message, IMessage $mime): bool
    {
        $vacation = MailboxVacation::find($box->id);
        if (! $vacation || ! $vacation->activeNow() || $message->folder === 'spam' || ! $vacation->updated_by) {
            return false;
        }
        $sender = strtolower(trim((string) $message->from_email));
        $local = strstr($sender, '@', true);
        if ($local === false || $local === '' || preg_match(self::NO_REPLY_SENDERS, $local) === 1) {
            return false;
        }
        if ($this->automated($mime)) {
            return false;
        }
        $own = Address::where('mailbox_id', $box->id)->pluck('email')->map(fn ($email) => strtolower($email))->all();
        $addressed = array_map('strtolower', [...($message->to ?? []), ...($message->cc ?? [])]);
        if (in_array($sender, $own, true) || array_intersect($own, $addressed) === []) {
            return false;
        }
        if ($vacation->contacts_only && ! Contact::where('user_id', $vacation->updated_by)->where('email', $sender)->exists()) {
            return false;
        }
        $since = Carbon::now()->subDays(self::REPLY_INTERVAL_DAYS)->max($vacation->updated_at ?? Carbon::now()->subDays(self::REPLY_INTERVAL_DAYS));
        $counted = ['pending', 'processing', 'sent', 'held'];
        if (VacationReply::where('mailbox_id', $box->id)->where('sender_email', $sender)->whereIn('status', $counted)->where('created_at', '>=', $since)->exists()
            || VacationReply::where('mailbox_id', $box->id)->whereIn('status', $counted)->where('created_at', '>=', Carbon::now()->subDay())->count() >= self::DAILY_LIMIT) {
            return false;
        }
        VacationReply::create(['mailbox_id' => $box->id, 'user_id' => $vacation->updated_by, 'message_id' => $message->id, 'sender_email' => $sender, 'status' => 'pending']);

        return true;
    }

    private function automated(IMessage $mime): bool
    {
        $header = fn (string $name) => strtolower(trim((string) $mime->getHeaderValue($name)));
        if (! in_array($header('Auto-Submitted'), ['', 'no'], true) || in_array($header('Precedence'), ['bulk', 'list', 'junk'], true)) {
            return true;
        }
        if ($mime->getHeader('List-Id') !== null || $mime->getHeader('List-Unsubscribe') !== null || $mime->getHeader('X-Autoreply') !== null) {
            return true;
        }
        $suppress = $header('X-Auto-Response-Suppress');
        if ($suppress !== '' && preg_match('/\b(all|autoreply|oof)\b/', $suppress) === 1) {
            return true;
        }
        $returnPath = $mime->getHeader('Return-Path');

        return $returnPath !== null && trim((string) $returnPath->getRawValue(), " <>\t") === '';
    }
}
