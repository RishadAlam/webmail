<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $mailbox_id
 * @property int|null $user_id
 * @property int|null $message_id
 * @property string $sender_email
 * @property string $status
 * @property string|null $error
 * @property string|null $draft_id
 */
class VacationReply extends Model
{
    protected $guarded = [];
}
