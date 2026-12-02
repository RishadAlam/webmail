<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Mailbox;
use App\Models\MailboxVacation;
use App\Models\VacationReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class VacationController extends Controller
{
    public function update(Request $request, Mailbox $mailbox): JsonResponse
    {
        Gate::authorize('send', $mailbox);
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'starts_on' => 'required_if_accepted:enabled|nullable|date_format:Y-m-d',
            'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
            'subject' => ['nullable', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body' => 'required_if_accepted:enabled|nullable|string|max:4000',
            'contacts_only' => 'sometimes|boolean',
            'timezone' => 'sometimes|timezone:all',
        ], ['starts_on.required_if_accepted' => 'Choose the first day.', 'body.required_if_accepted' => 'Write the reply people will receive.',
            'ends_on.after_or_equal' => 'The last day must be on or after the first day.']);
        $vacation = MailboxVacation::updateOrCreate(['mailbox_id' => $mailbox->id], [...$data, 'updated_by' => $request->user()->id]);

        return response()->json(self::payload($mailbox, $vacation));
    }

    /** @return array<string, mixed> */
    public static function payload(Mailbox $mailbox, ?MailboxVacation $vacation): array
    {
        return [
            'mailbox_id' => $mailbox->id,
            'email' => $mailbox->email,
            'enabled' => (bool) $vacation?->enabled,
            'active' => (bool) $vacation?->activeNow(),
            'starts_on' => $vacation?->starts_on?->toDateString(),
            'ends_on' => $vacation?->ends_on?->toDateString(),
            'subject' => $vacation->subject ?? '',
            'body' => $vacation->body ?? '',
            'contacts_only' => (bool) $vacation?->contacts_only,
            'timezone' => $vacation?->timezone,
            'recent' => VacationReply::where('mailbox_id', $mailbox->id)->latest('id')->limit(10)
                ->get(['sender_email', 'status', 'error', 'created_at'])->all(),
        ];
    }
}
