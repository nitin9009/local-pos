<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\ArchivedNeverDeleted;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A price list (ADR 0030), such as Wholesale: the prices the customer
 * groups on it pay. Change it only through App\Pricing\PriceListService.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property int|null $discount_basis_points off the normal price; 1000 is 10%
 * @property bool $round_to_rupee prices the list works out, to the nearest ₹1
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Collection<int, CustomerGroup> $customerGroups
 * @property-read Collection<int, PriceListPrice> $prices
 */
class PriceList extends Model
{
    use ArchivedNeverDeleted;
    use BelongsToTenant;
    use HasUuids;

    protected $fillable = ['name', 'discount_basis_points', 'round_to_rupee'];

    /** @return HasMany<CustomerGroup, $this> */
    public function customerGroups(): HasMany
    {
        return $this->hasMany(CustomerGroup::class)->orderBy('name');
    }

    /** @return HasMany<PriceListPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(PriceListPrice::class);
    }

    /** The percentage off as typed: "10", "7.5", or '' for none. */
    public function percentOff(): string
    {
        $points = $this->discount_basis_points;

        return $points === null ? '' : Decimal::trim(intdiv($points, 100).'.'.str_pad((string) ($points % 100), 2, '0', STR_PAD_LEFT));
    }

    protected function casts(): array
    {
        return [
            'discount_basis_points' => 'integer',
            'round_to_rupee' => 'boolean',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
