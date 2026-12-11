<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A price list's fixed price for a variant, or for a pack of it (ADR
 * 0030). Archived when it is taken off the list; set again, the same row
 * comes back.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $price_list_id
 * @property string $variant_id
 * @property string|null $pack_id
 * @property int $price_paise
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read PriceList $priceList
 * @property-read ItemVariant $variant
 * @property-read ItemPack|null $pack
 */
class PriceListPrice extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['price_list_id', 'variant_id', 'pack_id', 'price_paise'];

    /** @return BelongsTo<PriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /** @return BelongsTo<ItemVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ItemVariant::class, 'variant_id');
    }

    /** @return BelongsTo<ItemPack, $this> */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(ItemPack::class, 'pack_id');
    }

    protected function casts(): array
    {
        return [
            'price_paise' => 'integer',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
