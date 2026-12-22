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
 * Why a range of a series' numbers is missing (ADR 0037), for GSTR-1
 * Table 13. Numbers in the range that arrive later still fill it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $series_id
 * @property int $from_seq
 * @property int $to_seq
 * @property string $reason 'lost_with_device', or 'cancelled' (a rejected bill, ADR 0039)
 * @property string|null $device_id
 * @property string|null $handover_id
 * @property string $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DocumentNumberGap extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const LOST_WITH_DEVICE = 'lost_with_device';

    /** A printed bill an Admin rejected from the quarantine (ADR 0039; GSTR-1 Table 13). */
    public const CANCELLED = 'cancelled';

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A gap\'s reason is kept as recorded.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A gap\'s reason is never deleted.');
    }

    protected function casts(): array
    {
        return [
            'from_seq' => 'integer',
            'to_seq' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
