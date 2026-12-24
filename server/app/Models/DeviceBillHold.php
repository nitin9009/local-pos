<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A counter's bill, stored and numbered, that the poster couldn't post
 * (ADR 0044): kept with its reason for an Admin to accept or reject
 * (DeviceBillHolds). Never refused: the counter printed it.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $device_bill_id
 * @property string $reason one of REASONS
 * @property string|null $detail
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read DeviceBill $deviceBill
 * @property-read DeviceBillHoldDecision|null $decision
 */
class DeviceBillHold extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** The printed lines, total and payments don't add up. */
    public const FIGURES_INCONSISTENT = 'figures_inconsistent';

    /** An item, pack or tax rate the bill names isn't on the server. */
    public const UNKNOWN_ITEM = 'unknown_item';

    /** No financial year of the company covers the bill's date. */
    public const NO_OPEN_YEAR = 'no_open_year';

    /** The customer can't be found, and the bill needs one (B2B or credit). */
    public const CUSTOMER_REFUSED = 'customer_refused';

    /** Sent before the bill format was fixed (S7a): no lines to post. */
    public const OLD_FORMAT = 'old_format';

    /** A credit note whose bill is held: decided once the bill is (S7b-2). */
    public const BILL_HELD = 'bill_held';

    /** A credit note whose bill an Admin rejected: it can only be rejected too. */
    public const BILL_REJECTED = 'bill_rejected';

    /** A credit note returning more of a line than is left of it. */
    public const RETURN_EXCEEDS_SALE = 'return_exceeds_sale';

    /**
     * Never stored: what the Devices page shows for a note held as
     * BILL_HELD whose bill has been posted since. Accepting posts it.
     */
    public const BILL_POSTED = 'bill_posted';

    public const REASONS = [self::FIGURES_INCONSISTENT, self::UNKNOWN_ITEM, self::NO_OPEN_YEAR, self::CUSTOMER_REFUSED, self::OLD_FORMAT, self::BILL_HELD, self::BILL_REJECTED, self::RETURN_EXCEEDS_SALE];

    protected $guarded = ['*'];

    /** @return BelongsTo<DeviceBill, $this> */
    public function deviceBill(): BelongsTo
    {
        return $this->belongsTo(DeviceBill::class);
    }

    /** @return HasOne<DeviceBillHoldDecision, $this> */
    public function decision(): HasOne
    {
        return $this->hasOne(DeviceBillHoldDecision::class, 'hold_id');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A held bill is kept as it was held; an Admin answers it with a decision.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A held bill is kept as it was held; an Admin answers it with a decision.');
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
