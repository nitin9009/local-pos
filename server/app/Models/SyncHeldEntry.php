<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * The quarantine (ADR 0039): what a revoked device sent, a bill whose
 * number couldn't be recorded, and anything that couldn't be applied, kept
 * as received for an Admin to accept or reject (SyncHeldEntries).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_id
 * @property string $batch_id
 * @property string $entry_id
 * @property int $seq
 * @property string $kind
 * @property string $payload canonical JSON
 * @property string $payload_sha256
 * @property CarbonImmutable|null $device_time
 * @property string $reason one of REASONS
 * @property string|null $detail
 * @property string|null $sync_entry_id
 * @property string|null $conflict_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Device $device
 * @property-read SyncHeldDecision|null $decision
 */
class SyncHeldEntry extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const DEVICE_REVOKED = 'device_revoked';

    public const SEQUENCE_CONFLICT = 'sequence_conflict';

    public const NUMBER_REFUSED = 'number_refused';

    public const NUMBER_QUARANTINED = 'number_quarantined';

    public const INVALID_ENTRY = 'invalid_entry';

    public const UNKNOWN_KIND = 'unknown_kind';

    public const DUPLICATE_BILL = 'duplicate_bill';

    public const CUSTOMER_REFUSED = 'customer_refused';

    public const REASONS = [self::DEVICE_REVOKED, self::SEQUENCE_CONFLICT, self::NUMBER_REFUSED, self::NUMBER_QUARANTINED, self::INVALID_ENTRY, self::UNKNOWN_KIND, self::DUPLICATE_BILL, self::CUSTOMER_REFUSED];

    protected $guarded = ['*'];

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return HasOne<SyncHeldDecision, $this> */
    public function decision(): HasOne
    {
        return $this->hasOne(SyncHeldDecision::class, 'held_entry_id');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A held entry is kept as it arrived; an Admin answers it with a decision.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A held entry is kept as it arrived; an Admin answers it with a decision.');
    }

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'device_time' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
