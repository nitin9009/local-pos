<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * What a tax rate is from a date (ADR 0026 §3). In force from
 * effective_from until the rate's next version. A version in effect
 * can't be changed (trigger tax_rate_versions_frozen); none is deleted.
 *
 * A version may carry a price slab (ADR 0026 amendment of 8 Dec 2026): up
 * to slab_threshold_paise a piece, `rate` applies; above it, `rate_above`.
 * Billing applies it to each piece's value after discount (rateFor()).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $tax_rate_id
 * @property CarbonImmutable $effective_from a calendar date in India
 * @property string $rate numeric(7,4) percent, as a string: never a float
 * @property string $cess_rate numeric(7,4) percent; 0 since 1 Feb 2026
 * @property int|null $slab_threshold_paise the highest value a piece that still takes `rate`
 * @property string|null $rate_above numeric(7,4) percent above the threshold
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read TaxRate $taxRate
 */
class TaxRateVersion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['tax_rate_id', 'effective_from', 'rate', 'cess_rate', 'slab_threshold_paise', 'rate_above'];

    /** @return BelongsTo<TaxRate, $this> */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function hasSlab(): bool
    {
        return $this->slab_threshold_paise !== null && $this->rate_above !== null;
    }

    /**
     * The rate for one piece (or pair) worth $piecePaise after discount:
     * `rate` up to and including the threshold, `rate_above` beyond it.
     * Without a slab, always `rate`. Trimmed: "5", "18", "0.25".
     */
    public function rateFor(int $piecePaise): string
    {
        if ($piecePaise < 0) {
            throw new InvalidArgumentException('A piece\'s value is never negative.');
        }

        if ($this->hasSlab() && $piecePaise > (int) $this->slab_threshold_paise) {
            return Decimal::trim((string) $this->rate_above);
        }

        return Decimal::trim($this->rate);
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Tax rate versions are superseded, never deleted.');
    }

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'slab_threshold_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
