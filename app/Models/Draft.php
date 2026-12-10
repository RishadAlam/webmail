<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property list<string> $to
 * @property list<string> $cc
 * @property list<string> $bcc
 * @property string $kind
 * @property string $status
 * @property Carbon|null $send_at
 * @property string|null $schedule_error
 */
class Draft extends Model
{
    use HasUuids;

    protected $guarded = [];

    /** Statuses shown under Scheduled; neither can be edited or sent by hand. */
    public const SCHEDULED = ['scheduled', 'sending_scheduled'];

    protected $attributes = ['status' => 'draft', 'version' => 1, 'logical_bytes' => 0, 'kind' => 'message'];

    protected function casts(): array
    {
        return ['to' => 'array', 'cc' => 'array', 'bcc' => 'array', 'body' => 'encrypted', 'send_at' => 'datetime'];
    }
}
