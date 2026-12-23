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
 * A shift passed from one cashier to another (ADR 0042), with an optional
 * count of the cash, recorded and never posted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $shift_id
 * @property string $from_user
 * @property string $to_user
 * @property CarbonImmutable $handed_at
 * @property int|null $counted_cash_paise
 * @property int|null $expected_cash_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftHandover extends Model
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
            'handed_at' => 'immutable_datetime',
            'counted_cash_paise' => 'integer',
            'expected_cash_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
