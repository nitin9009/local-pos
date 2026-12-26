<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A counter's database key, encrypted on the device to an escrow public key
 * (ADR 0047 §7). The server can't open it. Stored as received, one row per
 * device, escrow key and database key; the newest row for a device wins.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_id
 * @property string $escrow_key_id
 * @property string $db_key_id
 * @property string $label
 * @property string $blob base64 of the 512-byte ciphertext
 * @property string $blob_sha256
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DeviceKeyEscrow extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** The blob never leaves through a model's array or JSON form. */
    protected $hidden = ['blob'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A key escrow is kept as received.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A key escrow is kept as received.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
