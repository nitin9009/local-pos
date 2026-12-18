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
 * One line of a posted voucher (ADR 0031 §5): a debit or a credit to one
 * account, naming the party on the customers and suppliers accounts. The
 * GST columns carry what GSTR-1 and GSTR-3B are built from. Never changed.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $company_id
 * @property string $voucher_id
 * @property int $line_no
 * @property CarbonImmutable $posting_date
 * @property string $account_id
 * @property string|null $party_id
 * @property int $debit_paise
 * @property int $credit_paise
 * @property string|null $tax_rate
 * @property string|null $supply_type
 * @property string|null $supply_to
 * @property string|null $place_of_supply
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Voucher $voucher
 * @property-read Account $account
 * @property-read Party|null $party
 */
class VoucherLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const SUPPLY_TYPES = ['taxable', 'exempt', 'nil_rated', 'non_gst'];

    public const SUPPLY_TO = ['b2b', 'b2c'];

    protected $guarded = ['*'];

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Posted voucher lines never change: reverse the voucher instead.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Posted voucher lines are never deleted: reverse the voucher instead.');
    }

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'posting_date' => 'immutable_date',
            'debit_paise' => 'integer',
            'credit_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
