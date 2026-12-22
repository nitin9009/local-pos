<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * The last number a replaced counter PC printed, for one document type, as
 * an Admin recorded it (ADR 0037). The new device starts after `cutoff`;
 * the old device's numbers above it go to the quarantine.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $counter_id
 * @property string $device_id the replaced device
 * @property string $doc_type
 * @property string $series_id
 * @property string|null $entered_number null when the Admin confirmed nothing is missing
 * @property int $cutoff
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Device $device
 */
class CounterHandover extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A counter handover is kept as recorded.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A counter handover is never deleted.');
    }

    protected function casts(): array
    {
        return [
            'cutoff' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
