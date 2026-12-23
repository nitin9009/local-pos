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
 * Cash counted in a shift's drawer (ADR 0042), with what was expected in
 * each mode when it was counted: a document added later never changes a
 * recorded difference. UPI and card totals are what the machines said,
 * recorded and never posted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $shift_id
 * @property string $counted_by
 * @property CarbonImmutable $counted_at
 * @property bool $blind
 * @property int $cash_paise
 * @property array<int|string, int>|null $denominations
 * @property int|null $upi_paise
 * @property int|null $card_paise
 * @property int $expected_cash_paise
 * @property int $expected_upi_paise
 * @property int $expected_card_paise
 * @property int $credit_paise
 * @property int $difference_paise counted less expected cash
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftCount extends Model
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
            'counted_at' => 'immutable_datetime',
            'blind' => 'boolean',
            'cash_paise' => 'integer',
            'denominations' => 'array',
            'upi_paise' => 'integer',
            'card_paise' => 'integer',
            'expected_cash_paise' => 'integer',
            'expected_upi_paise' => 'integer',
            'expected_card_paise' => 'integer',
            'credit_paise' => 'integer',
            'difference_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
