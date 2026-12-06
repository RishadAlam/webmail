<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $device_hash
 * @property int $user_id
 * @property string $password_fingerprint
 * @property int $auth_version
 * @property int|null $mfa_epoch
 * @property Carbon $last_used_at
 * @property Carbon $expires_at
 */
class RememberedAccount extends Model
{
    protected $fillable = ['device_hash', 'user_id', 'password_fingerprint', 'auth_version', 'mfa_epoch', 'last_used_at', 'expires_at'];

    protected $hidden = ['device_hash', 'password_fingerprint'];

    protected function casts(): array
    {
        return ['mfa_epoch' => 'integer', 'auth_version' => 'integer', 'last_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }
}
