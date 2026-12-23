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
 * An Admin's answer to a held bill (ADR 0044): accepted (posted) or
 * rejected (its number cancelled), with a reason where one is needed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $hold_id
 * @property string $decision accepted|rejected
 * @property string|null $reason
 * @property string $decided_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DeviceBillHoldDecision extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A decision on a held bill is final.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A decision on a held bill is final.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
