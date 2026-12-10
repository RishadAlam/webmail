<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property array<string, mixed>|null $preferences
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $recovery_email
 * @property Carbon|null $recovery_email_verified_at
 * @property int $auth_version
 * @property int|null $avatar_version
 * @property-read string|null $avatar_url
 * @property int|null $background_version
 * @property-read string|null $background_url
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'recovery_email'])]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    protected $attributes = ['active' => true, 'role' => 'member'];

    protected $appends = ['avatar_url', 'background_url'];

    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /** @return Attribute<string|null, never> */
    protected function avatarUrl(): Attribute
    {
        return Attribute::get($this->avatarPath(...));
    }

    /** @return Attribute<string|null, never> */
    protected function backgroundUrl(): Attribute
    {
        return Attribute::get($this->backgroundPath(...));
    }

    private function backgroundPath(): ?string
    {
        return $this->background_version ? '/backgrounds/'.$this->id.'?v='.$this->background_version : null;
    }

    private function avatarPath(): ?string
    {
        return $this->avatar_version ? '/avatars/'.$this->id.'?v='.$this->avatar_version : null;
    }

    /** @return HasMany<TrustedDevice, $this> */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    public function maskedRecoveryEmail(): ?string
    {
        if (! $this->recovery_email || ! $this->recovery_email_verified_at) {
            return null;
        }
        [$local, $domain] = explode('@', $this->recovery_email, 2);

        return mb_substr($local, 0, 2).str_repeat('•', max(1, mb_strlen($local) - 2)).'@'.$domain;
    }

    /** @return BelongsToMany<Mailbox, $this> */
    public function mailboxes(): BelongsToMany
    {
        return $this->belongsToMany(Mailbox::class)->withPivot('can_send');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'active' => 'boolean',
            'preferences' => 'array',
            'password' => 'hashed',
            'recovery_email' => 'encrypted',
            'recovery_email_verified_at' => 'datetime',
            'auth_version' => 'integer',
            /* @chisel-2fa */
            'two_factor_confirmed_at' => 'datetime',
            /* @end-chisel-2fa */
        ];
    }
}
