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
 * A shift's close (ADR 0042): the count it closed with, and the tolerance
 * then. Within it, the difference was posted at the close; beyond it, the
 * close waits for a ShiftApproval, which posts it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $shift_id
 * @property string $count_id
 * @property string $closed_by
 * @property CarbonImmutable $closed_at
 * @property CarbonImmutable $closed_on
 * @property int $tolerance_paise
 * @property bool $needs_approval
 * @property string|null $voucher_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftClose extends Model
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
            'closed_at' => 'immutable_datetime',
            'closed_on' => 'immutable_date',
            'tolerance_paise' => 'integer',
            'needs_approval' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
