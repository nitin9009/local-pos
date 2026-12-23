<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A bill with lines cleared at a web counter without saving (ADR 0042):
 * its UUID, line count and total, never its lines or customer, on the
 * shift open then, if any.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $counter_id
 * @property string|null $shift_id
 * @property string $cleared_by
 * @property CarbonImmutable $cleared_at
 * @property int $line_count
 * @property int $total_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ClearedBill extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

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
            'cleared_at' => 'immutable_datetime',
            'line_count' => 'integer',
            'total_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
