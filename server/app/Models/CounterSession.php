<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A cashier signed in by PIN on one device (ADR 0023). The token is kept
 * only as SHA-256. Ended, not deleted. Change it only through
 * App\Counter\CounterSessions.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_id
 * @property string $membership_id
 * @property string $token_hash
 * @property bool $must_change
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $last_activity_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $ended_at
 * @property string|null $end_reason
 * @property-read Membership $membership
 * @property-read Device $device
 */
class CounterSession extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const END_SIGNED_OUT = 'signed_out';

    public const END_IDLE = 'idle';

    public const END_EXPIRED = 'expired';

    public const END_ACCESS_REMOVED = 'access_removed';

    public const END_PIN_RESET = 'pin_reset';

    public const END_DEVICE_REVOKED = 'device_revoked';

    /** Every field is set by CounterSessions. */
    protected $guarded = ['*'];

    protected $hidden = ['token_hash'];

    /** @return BelongsTo<Membership, $this> */
    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function isOpen(): bool
    {
        return $this->ended_at === null;
    }

    protected function casts(): array
    {
        return [
            'must_change' => 'boolean',
            'started_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
