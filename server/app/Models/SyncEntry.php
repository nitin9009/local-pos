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
 * An entry an approved device pushed, in its sequence (ADR 0039): a bill, a
 * credit note, a PIN event or a customer, kept as received with its
 * SHA-256, so a resent entry can be compared.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_id
 * @property string $batch_id
 * @property int $seq
 * @property string $kind
 * @property string $payload canonical JSON
 * @property string $payload_sha256
 * @property CarbonImmutable|null $device_time the counter's own clock, never trusted
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Device $device
 */
class SyncEntry extends Model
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
        throw new LogicException('A pushed entry is kept as it arrived.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A pushed entry is kept as it arrived.');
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
