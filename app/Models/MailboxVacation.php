<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $mailbox_id
 * @property bool $enabled
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property string|null $subject
 * @property string|null $body
 * @property bool $contacts_only
 * @property string $timezone
 * @property int|null $updated_by
 * @property Carbon|null $updated_at
 */
class MailboxVacation extends Model
{
    protected $primaryKey = 'mailbox_id';

    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'contacts_only' => 'boolean', 'starts_on' => 'date', 'ends_on' => 'date', 'body' => 'encrypted'];
    }

    /** Whether replies go out now, judged by the calendar day in the owner's time zone. */
    public function activeNow(): bool
    {
        $today = Carbon::now($this->timezone ?: 'UTC')->toDateString();

        return $this->enabled && $this->starts_on !== null && $this->starts_on->toDateString() <= $today
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $today);
    }
}
