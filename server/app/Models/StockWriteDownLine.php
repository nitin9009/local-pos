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
 * One variant of a write-down run (ADR 0032 amendment of 25 Dec 2026):
 * what was held on the day and when posted, its value on the day, the
 * selling price without GST, selling cost and NRV per base unit, what was
 * written down and the share corrected through cost of goods sold. Never
 * changed or deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $write_down_id
 * @property int $line_no
 * @property string $variant_id
 * @property string $held_on_date
 * @property string $held_now
 * @property int $value_on_date_paise
 * @property int|null $selling_price_paise
 * @property int|null $selling_cost_paise
 * @property int|null $offered_nrv_paise
 * @property int $nrv_paise
 * @property int $amount_paise
 * @property int $corrected_paise
 * @property string|null $writes_back_line_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read StockWriteDown $writeDown
 * @property-read ItemVariant $variant
 * @property-read StockWriteDownLine|null $writesBack
 */
class StockWriteDownLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return BelongsTo<StockWriteDown, $this> */
    public function writeDown(): BelongsTo
    {
        return $this->belongsTo(StockWriteDown::class, 'write_down_id');
    }

    /** @return BelongsTo<StockWriteDownLine, $this> the write-down line a write-back line writes back */
    public function writesBack(): BelongsTo
    {
        return $this->belongsTo(StockWriteDownLine::class, 'writes_back_line_id');
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A write-down line never changes.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A write-down line is never deleted.');
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'value_on_date_paise' => 'integer',
            'selling_price_paise' => 'integer',
            'selling_cost_paise' => 'integer',
            'offered_nrv_paise' => 'integer',
            'nrv_paise' => 'integer',
            'amount_paise' => 'integer',
            'corrected_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
