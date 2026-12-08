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
 * An item category, at most two levels deep (ADR 0028 §1). Change it only
 * through App\Items\ItemCatalogueService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $parent_id
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read ItemCategory|null $parent
 */
class ItemCategory extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    public const NAME_MAX = 60;

    protected $fillable = ['name', 'parent_id'];

    /** @return BelongsTo<ItemCategory, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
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
