<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A cashier's PIN (ADR 0023). Change it only through App\Pins\CashierPins
 * and App\Counter\CounterSessions. Never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $membership_id
 * @property string $pin_hash
 * @property int $pepper_version
 * @property list<array{hash: string, pepper_version: int}> $previous_pins
 * @property int $pin_version
 * @property bool $must_change
 * @property CarbonImmutable|null $temporary_expires_at
 * @property string|null $set_by
 * @property CarbonImmutable $set_at
 * @property int $failed_in_row
 * @property int $lock_level
 * @property CarbonImmutable|null $locked_until
 * @property-read Membership $membership
 */
class CashierPin extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** Every field is set by the services. */
    protected $guarded = ['*'];

    protected $hidden = ['pin_hash', 'previous_pins'];

    protected $attributes = [
        'previous_pins' => '[]',
        'pin_version' => 1,
        'must_change' => false,
        'failed_in_row' => 0,
        'lock_level' => 0,
    ];

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function isTemporaryExpired(): bool
    {
        return $this->temporary_expires_at !== null && $this->temporary_expires_at->isPast();
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('PINs are reset, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'previous_pins' => 'array',
            'pepper_version' => 'integer',
            'pin_version' => 'integer',
            'must_change' => 'boolean',
            'temporary_expires_at' => 'immutable_datetime',
            'set_at' => 'immutable_datetime',
            'failed_in_row' => 'integer',
            'lock_level' => 'integer',
            'locked_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
