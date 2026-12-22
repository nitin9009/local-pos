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
 * A billing point in a branch (ADR 0022). Change it only through
 * App\Devices\CounterService. Archived, never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $branch_id
 * @property string $name
 * @property string|null $code up to 4 letters or digits, for invoice numbers (ADR 0025)
 * @property string $kind device (the counter app) or web (the browser); fixed once created (ADR 0035)
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Branch $branch
 */
class Counter extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** A PC with the counter app: it numbers its own bills (ADR 0037). */
    public const KIND_DEVICE = 'device';

    /** The web counter at /counter: the server numbers its bills (ADR 0035). */
    public const KIND_WEB = 'web';

    public const KINDS = [self::KIND_DEVICE, self::KIND_WEB];

    protected $fillable = ['branch_id', 'name', 'code', 'kind'];

    protected $attributes = ['kind' => self::KIND_DEVICE];

    public function isWeb(): bool
    {
        return $this->kind === self::KIND_WEB;
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<Device, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Counters are archived, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
