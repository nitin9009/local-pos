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
 * Cash into or out of a shift's drawer (ADR 0042), with a reason from
 * App\Shifts\ShiftCashReasons. A note on the shift: the money stays in
 * the one Cash account, so nothing is posted. A mistake is corrected by
 * an opposite move naming it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $shift_id
 * @property string $direction in or out
 * @property string $reason
 * @property int $amount_paise
 * @property string|null $note
 * @property string|null $corrects_id
 * @property string $created_by
 * @property CarbonImmutable $moved_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftCashMove extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const IN = 'in';

    public const OUT = 'out';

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
            'amount_paise' => 'integer',
            'moved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
