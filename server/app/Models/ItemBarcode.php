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
 * A barcode for a variant, or for a pack of it (ADR 0028 §6). Unique per
 * business among active barcodes; looked up with = only.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $variant_id
 * @property string|null $pack_id
 * @property string $barcode UPC-A stored in its 13-digit EAN form
 * @property string $symbology ean8, ean13, upca or other
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ItemVariant $variant
 * @property-read ItemPack|null $pack
 */
class ItemBarcode extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['variant_id', 'pack_id', 'barcode', 'symbology'];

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
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
