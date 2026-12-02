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
 * Write access within a support session (ADR 0024 §3), approved separately
 * by the owner, narrower and shorter. Kept for the record.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $support_session_id
 * @property list<string> $permissions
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
 * @property CarbonImmutable|null $first_used_at
 * @property string|null $ended_by
 * @property CarbonImmutable|null $ended_at
 * @property string|null $end_reason
 * @property-read SupportSession $session
 */
class SupportElevation extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** Every field is set by SupportAccess. */
    protected $guarded = ['*'];

    /** @return BelongsTo<SupportSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(SupportSession::class, 'support_session_id');
    }

    public function isPending(): bool
    {
        return $this->status === SupportSession::STATUS_REQUESTED && $this->request_expires_at->isFuture();
    }

    public function isOpen(): bool
    {
        return $this->status === SupportSession::STATUS_APPROVED && $this->access_until !== null && $this->access_until->isFuture();
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Support elevations are kept for the record.');
    }

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'minutes' => 'integer',
            'requested_at' => 'immutable_datetime',
            'request_expires_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'access_until' => 'immutable_datetime',
            'denied_at' => 'immutable_datetime',
            'first_used_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
