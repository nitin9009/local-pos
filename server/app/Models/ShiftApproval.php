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
 * A close beyond the tolerance, approved (ADR 0042), naming the count
 * approved and the difference's voucher. self_approved: by the person who
 * closed it, allowed only when nobody else may approve at the branch.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $shift_id
 * @property string $count_id
 * @property string $approved_by
 * @property CarbonImmutable $approved_at
 * @property bool $self_approved
 * @property string|null $voucher_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ShiftApproval extends Model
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
            'approved_at' => 'immutable_datetime',
            'self_approved' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
