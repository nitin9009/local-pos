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
 * What a tax rate is from a date (ADR 0026 §3). In force from
 * effective_from until the rate's next version. A version in effect
 * can't be changed (trigger tax_rate_versions_frozen); none is deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $tax_rate_id
 * @property CarbonImmutable $effective_from a calendar date in India
 * @property string $rate numeric(7,4) percent, as a string: never a float
 * @property string $cess_rate numeric(7,4) percent; 0 since 1 Feb 2026
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read TaxRate $taxRate
 */
class TaxRateVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['tax_rate_id', 'effective_from', 'rate', 'cess_rate'];

    /** @return BelongsTo<TaxRate, $this> */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Tax rate versions are superseded, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
