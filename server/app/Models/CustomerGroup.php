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
 * A customer group (ADR 0029): one group per customer. Its customers pay
 * the prices of its price list, if it has one (ADR 0030). Change it only
 * through App\Parties\CustomerGroupService, and its price list only
 * through App\Pricing\PriceListService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $price_list_id
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read PriceList|null $priceList
 */
class CustomerGroup extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    public const NAME_MAX = 60;

    protected $fillable = ['name'];

    /** @return BelongsTo<PriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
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
