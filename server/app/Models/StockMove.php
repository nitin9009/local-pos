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
 * One line of the stock ledger (ADR 0032): a quantity of a variant into
 * (positive) or out of (negative) a godown, in the item's base unit, and
 * what it is worth in paise. Written only by PostingService, with the
 * voucher that values it; never changed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $voucher_id
 * @property int $line_no
 * @property CarbonImmutable $posting_date
 * @property string $godown_id
 * @property string $variant_id
 * @property string $quantity numeric(15,3), as a string, signed
 * @property int $value_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Voucher $voucher
 * @property-read Godown $godown
 * @property-read ItemVariant $variant
 */
class StockMove extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Godown, $this> */
    public function godown(): BelongsTo
    {
        return $this->belongsTo(Godown::class);
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'variant_id');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Posted stock moves never change: reverse the voucher instead.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Posted stock moves are never deleted: reverse the voucher instead.');
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'posting_date' => 'immutable_date',
            'value_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
