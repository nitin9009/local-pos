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
 * A bill or credit note a counter printed, received and numbered (ADR
 * 0039): the saved document for the numbering rule. It waits here until
 * the BillPoster posts it (ADR 0044). An exchange is one row, its credit
 * note's, naming the new bill it settles (exchange_bill_id).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_id
 * @property string $counter_id
 * @property string $company_id
 * @property string $doc_type
 * @property string $number
 * @property CarbonImmutable $document_date
 * @property string $document_number_id
 * @property string|null $sync_entry_id
 * @property string|null $held_entry_id
 * @property string|null $invoice_id the bill a credit note returns (ADR 0044 amendment)
 * @property string|null $exchange_bill_id the new bill an exchange's credit note settles, sent in the same entry
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $shift_id the shift it was printed in, as sent (S7b-3a)
 * @property-read Device $device
 * @property-read SyncEntry|null $syncEntry
 * @property-read SyncHeldEntry|null $heldEntry
 */
class DeviceBill extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return BelongsTo<SyncEntry, $this> */
    public function syncEntry(): BelongsTo
    {
        return $this->belongsTo(SyncEntry::class);
    }

    /** @return BelongsTo<SyncHeldEntry, $this> */
    public function heldEntry(): BelongsTo
    {
        return $this->belongsTo(SyncHeldEntry::class, 'held_entry_id');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A received bill is kept as it arrived.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A received bill is kept as it arrived.');
    }

    protected function casts(): array
    {
        return [
            'document_date' => 'immutable_date',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
