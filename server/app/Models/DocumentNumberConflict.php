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
 * A printed bill whose number couldn't be recorded (ADR 0037): already
 * recorded for another bill, or issued by a replaced device after its
 * handover. The bill was handed over, so it is kept for an Admin, never
 * refused.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $counter_id
 * @property string $device_id
 * @property string $doc_type
 * @property int $financial_year
 * @property string $series_id
 * @property int $seq
 * @property string $number
 * @property string $document_id
 * @property CarbonImmutable $document_date
 * @property string $reason 'number_taken' or 'after_handover'
 * @property string|null $existing_number_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Counter $counter
 * @property-read Device $device
 */
class DocumentNumberConflict extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const NUMBER_TAKEN = 'number_taken';

    public const AFTER_HANDOVER = 'after_handover';

    protected $guarded = ['*'];

    /** @return BelongsTo<Counter, $this> */
    public function counter(): BelongsTo
    {
        return $this->belongsTo(Counter::class);
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A quarantined number is kept as it arrived.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A quarantined number is never deleted.');
    }

    protected function casts(): array
    {
        return [
            'financial_year' => 'integer',
            'seq' => 'integer',
            'document_date' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
