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
 * The party a counter-made customer became (ADR 0039), found by the
 * counter's own ID: created, the party already holding its GSTIN, or
 * created though another party has its phone (a possible duplicate).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $counter_customer_id
 * @property string $party_id
 * @property string $device_id
 * @property string $sync_entry_id
 * @property string $match 'created', 'gstin' or 'phone'
 * @property string|null $duplicate_of_party_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Party $party
 */
class CounterCustomerLink extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const CREATED = 'created';

    public const GSTIN = 'gstin';

    public const PHONE = 'phone';

    protected $guarded = ['*'];

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A customer link is kept as made.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A customer link is kept as made.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
