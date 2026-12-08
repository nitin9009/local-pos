<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ArchivedNeverDeleted;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * What is actually sold (ADR 0028 §2): an item's default variant, or a
 * size or colour of it. Holds the prices; barcodes and stock attach here.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $item_id
 * @property string|null $sku upper case
 * @property array<string, string> $options size, colour…: name => value
 * @property int|null $mrp_paise
 * @property int $sale_price_paise
 * @property int|null $cost_paise
 * @property bool $is_default
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Item $item
 * @property-read Collection<int, ItemBarcode> $barcodes
 */
class ItemVariant extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    /** Options per variant, and characters per name or value. */
    public const OPTIONS_MAX = 3;

    public const OPTION_LENGTH_MAX = 30;

    protected $fillable = ['item_id', 'sku', 'options', 'mrp_paise', 'sale_price_paise', 'cost_paise'];

    /** @var array<string, mixed> the column defaults, before a reload */
    protected $attributes = ['options' => '{}', 'is_default' => false];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return HasMany<ItemBarcode, $this> */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ItemBarcode::class, 'variant_id')->orderBy('id');
    }

    /**
     * Always a JSON object, {} when empty: an empty PHP array would encode
     * as [], which item_variants_options_check refuses.
     *
     * @return Attribute<array<string, string>, array<string, string>>
     */
    protected function options(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): array => $value === null ? [] : array_map(strval(...), (array) json_decode($value, true, flags: JSON_THROW_ON_ERROR)),
            set: fn (array $value): string => json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    protected function casts(): array
    {
        return [
            // Read and written by options() above; the cast makes the dirty
            // check compare values, not jsonb's spacing.
            'options' => 'array',
            'mrp_paise' => 'integer',
            'sale_price_paise' => 'integer',
            'cost_paise' => 'integer',
            'is_default' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
