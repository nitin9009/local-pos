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
 * A signed batch a counter pushed that brought something new (ADR 0039),
 * kept as it arrived: its body and signature can be checked later.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_id
 * @property string $via 'token' or 'signature' (a revoked device)
 * @property string $body
 * @property string $signature
 * @property int $first_seq
 * @property int $last_seq
 * @property int $entry_count
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Device $device
 */
class SyncBatch extends Model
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
        throw new LogicException('A pushed batch is kept as it arrived.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A pushed batch is kept as it arrived.');
    }

    protected function casts(): array
    {
        return [
            'first_seq' => 'integer',
            'last_seq' => 'integer',
            'entry_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
