<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A Super Admin's support access to one business (ADR 0024). Change it only
 * through App\SupportAccess\SupportAccess. Kept for the record.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $requested_by
 * @property string $reason
 * @property int $minutes
 * @property string $status
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $request_expires_at
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $access_until
 * @property string|null $denied_by
 * @property CarbonImmutable|null $denied_at
 * @property string|null $denial_reason
 * @property CarbonImmutable|null $last_entered_at
 * @property string|null $ended_by
 * @property CarbonImmutable|null $ended_at
 * @property string|null $end_reason
 * @property-read User $requester
 * @property-read User|null $approver
 * @property-read User|null $ender
 */
class SupportSession extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DENIED = 'denied';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_ENDED = 'ended';

    /** Every field is set by SupportAccess. */
    protected $guarded = ['*'];

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function ender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by');
    }

    /** @return HasMany<SupportElevation, $this> */
    public function elevations(): HasMany
    {
        return $this->hasMany(SupportElevation::class);
    }

    /** Waiting for the owner, and not yet past its 24 hours. */
    public function isPending(): bool
    {
        return $this->status === self::STATUS_REQUESTED && $this->request_expires_at->isFuture();
    }

    /** Approved, not ended, and inside its window: the Super Admin may be in. */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_APPROVED && $this->access_until !== null && $this->access_until->isFuture();
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Support sessions are kept for the record.');
    }

    protected function casts(): array
    {
        return [
            'minutes' => 'integer',
            'requested_at' => 'immutable_datetime',
            'request_expires_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'access_until' => 'immutable_datetime',
            'denied_at' => 'immutable_datetime',
            'last_entered_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
