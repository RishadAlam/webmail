<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $device_hash
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $public_key
 * @property string $auth_token
 * @property string $content_encoding
 * @property int $auth_version
 * @property string $label
 * @property int $failures
 * @property Carbon|null $last_sent_at
 */
class PushSubscription extends Model
{
    protected $fillable = ['user_id', 'device_hash', 'endpoint', 'endpoint_hash', 'public_key', 'auth_token', 'content_encoding', 'auth_version', 'label', 'failures', 'last_sent_at'];

    protected $hidden = ['device_hash', 'endpoint', 'endpoint_hash', 'public_key', 'auth_token'];

    protected function casts(): array
    {
        return ['endpoint' => 'encrypted', 'auth_token' => 'encrypted', 'auth_version' => 'integer', 'failures' => 'integer', 'last_sent_at' => 'datetime'];
    }
}
