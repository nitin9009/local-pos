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
 * A fixed conversion: 1 from-unit = factor to-units (ADR 0026 §2). Never
 * edited: a wrong one is archived and added again. Change it only through
 * App\Masters\UnitService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $from_unit_id
 * @property string $to_unit_id
 * @property string $factor numeric(18,6), as a string: never a float
 * @property string|null $system_key
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Unit $from
 * @property-read Unit $to
 */
class UnitConversion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['from_unit_id', 'to_unit_id', 'factor'];

    /** @return BelongsTo<Unit, $this> */
    public function from(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'from_unit_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function to(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'to_unit_id');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Unit conversions are archived, never deleted.');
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
