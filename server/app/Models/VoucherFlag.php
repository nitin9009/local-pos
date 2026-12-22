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
 * What a voucher leaves for review (ADR 0040 §6), written with it by the
 * Posting Service and never changed or deleted. No party data.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $voucher_id
 * @property string $flag one of the constants below
 * @property string|null $variant_id
 * @property string|null $branch_id
 * @property int|null $amount_paise the correction, or how far over the credit limit
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class VoucherFlag extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** A sale took a variant out at ₹0: no stock on hand and no saved cost. */
    public const SOLD_WITHOUT_COST = 'sold_without_cost';

    /** Stock coming in filled a hole below zero, and corrected the cost of what was sold. */
    public const COST_CORRECTED = 'cost_corrected';

    /** A credit sale took the customer's balance over their credit limit. */
    public const OVER_CREDIT_LIMIT = 'over_credit_limit';

    protected $guarded = ['*'];

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('A voucher’s flags never change.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('A voucher’s flags are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'amount_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
