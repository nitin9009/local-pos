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
 * A shift at a counter (ADR 0042): opened with a float by a user, at a
 * web counter or, from S7b, recorded by a counter's device. Open until it
 * has a ShiftClose. Its business date is the India calendar date at
 * opening, kept by a shift past midnight.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $branch_id
 * @property string $counter_id
 * @property CarbonImmutable $business_date
 * @property string $opened_by
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable $received_at
 * @property int $float_paise
 * @property string $source web or device
 * @property string|null $device_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Counter $counter
 */
class CounterShift extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const SOURCE_WEB = 'web';

    public const SOURCE_DEVICE = 'device';

    protected $guarded = ['*'];

    /** @return BelongsTo<Counter, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(Counter::class);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Shifts are kept as recorded: a correction is a new entry.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Shifts are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'business_date' => 'immutable_date',
            'opened_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'float_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
