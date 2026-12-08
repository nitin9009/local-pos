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
 * A unit of measure in a business, mapped to a GST UQC (ADR 0026 §2).
 * Change it only through App\Masters\UnitService. Archived, never deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $symbol
 * @property string $uqc_code
 * @property int $decimals decimal places a quantity may have, 0 to 3
 * @property string|null $system_key set on the defaults (DefaultMasters)
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read UqcCode $uqc
 */
class Unit extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['name', 'symbol', 'uqc_code', 'decimals'];

    /** @return BelongsTo<UqcCode, $this> */
    public function uqc(): BelongsTo
    {
        return $this->belongsTo(UqcCode::class, 'uqc_code', 'code');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Units are archived, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'decimals' => 'integer',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
