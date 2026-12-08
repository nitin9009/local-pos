<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An item (ADR 0028): what is sold or bought. Prices, barcodes and stock
 * belong to its variants; every item has one default variant. Change it
 * only through App\Items\ItemService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $kind goods or service; fixed once created
 * @property string|null $category_id
 * @property string|null $brand_id
 * @property string|null $hsn_code
 * @property string $tax_rate_id
 * @property string $base_unit_id fixed once created
 * @property bool $prices_include_tax
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ItemCategory|null $category
 * @property-read Brand|null $brand
 * @property-read TaxRate $taxRate
 * @property-read Unit $baseUnit
 * @property-read ItemVariant|null $defaultVariant
 * @property-read Collection<int, ItemVariant> $variants
 * @property-read Collection<int, ItemPack> $packs
 */
class Item extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    public const KINDS = ['goods', 'service'];

    public const NAME_MAX = 120;

    protected $fillable = ['name', 'kind', 'category_id', 'brand_id', 'hsn_code', 'tax_rate_id', 'base_unit_id', 'prices_include_tax'];

    /** @return BelongsTo<ItemCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'category_id');
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** @return BelongsTo<TaxRate, $this> */
    public function taxRate(): BelongsTo
    {
        return $this->belongsTo(TaxRate::class);
    }

    /** @return BelongsTo<Unit, $this> */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_id');
    }

    /** @return HasOne<ItemVariant, $this> */
    public function defaultVariant(): HasOne
    {
        return $this->hasOne(ItemVariant::class)->where('is_default', true);
    }

    /** @return HasMany<ItemVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ItemVariant::class)->orderByDesc('is_default')->orderBy('id');
    }

    /** @return HasMany<ItemPack, $this> */
    public function packs(): HasMany
    {
        return $this->hasMany(ItemPack::class)->orderBy('id');
    }

    protected function casts(): array
    {
        return [
            'prices_include_tax' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
