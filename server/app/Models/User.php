<?php

namespace App\Models;

use App\Audit\Actor;
use App\Authorization\TwoFactorRule;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;
use LogicException;

/**
 * A person who signs in to the back office (ADR 0007: global identity).
 *
 * @property string $id UUIDv7
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property CarbonImmutable|null $two_factor_prompt_dismissed_at when the suggestion to set it up was last dismissed
 * @property bool $is_super_admin
 * @property CarbonImmutable|null $deactivated_at
 * @property string $locale en or hi (ADR 0019)
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable, TwoFactorAuthenticatable;

    /**
     * Defaults for a new model, so a user that hasn't been reloaded since it
     * was created still answers mustUseTwoFactor() correctly.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_super_admin' => false,
        'locale' => 'en',
    ];

    /**
     * The reason for the change being saved, which UserObserver records in
     * the audit log. Not an attribute; cleared once it has been recorded.
     */
    public ?string $auditReason = null;

    /**
     * Who is making the change being saved, when that isn't the signed-in
     * user (for example a Super Admin acting from a console command).
     */
    public ?Actor $auditActor = null;

    /**
     * Whether this user may only use the back office with two-factor sign-in
     * set up and confirmed, and may not turn it off (ADR 0027).
     *
     * Super Admins always: they reach every business, and support access
     * needs a current code (ADR 0024). Admins and Accountants of a business
     * that requires it (see TwoFactorRule). Everyone else chooses.
     *
     * is_super_admin is never mass-assignable. Only
     * `platform:create-super-admin` and UserAdministration set it.
     */
    public function mustUseTwoFactor(): bool
    {
        return app(TwoFactorRule::class)->requiredBy($this) !== null;
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /**
     * Users are deactivated, never deleted (ADR 0018): the audit trail and
     * every document a user touched must keep pointing at them. The runtime
     * database user has no DELETE on users either.
     */
    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Users are never deleted. Deactivate the user instead.');
    }

    /**
     * Two-factor sign-in is set up and confirmed (Fortify's "confirm" step).
     */
    public function hasConfirmedTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_super_admin' => 'boolean',
            'deactivated_at' => 'immutable_datetime',
            'two_factor_prompt_dismissed_at' => 'immutable_datetime',
        ];
    }
}
