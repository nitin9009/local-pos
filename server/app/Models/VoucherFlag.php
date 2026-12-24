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

    /**
     * A credit note that reduces no output tax (ADR 0041): a financial
     * credit note after the s.34(2) cutoff, or one against a bill of supply.
     * Left out of GSTR-1's credit notes.
     */
    public const GST_NOT_REDUCED = 'gst_not_reduced';

    /**
     * A GST credit note to a registered buyer: the tax reduction holds only
     * once the buyer has reversed the matching input tax credit (s.34(2)
     * proviso, Finance Act 2025). For GSTR-1, GSTR-3B and later IMS work.
     */
    public const ITC_REVERSAL_PENDING = 'itc_reversal_pending';

    /** A counter's printed figures differ from the server's working of its lines (ADR 0044). */
    public const FIGURES_DIFFER = 'figures_differ';

    /** Cash of ₹2,00,000 or more on one counter bill (IncomeTaxSections::CASH_RECEIVED; ADR 0044). */
    public const CASH_RECEIPT_LIMIT = 'cash_receipt_limit';

    /** A counter app's pay-out recorded by a cashier without the right to it (S7b-3b). */
    public const WITHOUT_RIGHT = 'without_right';

    /** A director's loan of ₹20,000 or more taken in cash (IncomeTaxSections::LOAN_TAKEN_IN_CASH; S7b-3b). */
    public const CASH_LOAN_LIMIT = 'cash_loan_limit';

    /** A director's loan of ₹20,000 or more repaid in cash (IncomeTaxSections::LOAN_REPAID_IN_CASH; S7b-3b). */
    public const CASH_REPAYMENT_LIMIT = 'cash_repayment_limit';

    /** A director's cash out that left the Directors' loan account in debit, by how much (Companies Act, 2013 s.185; S7b-3b). */
    public const DIRECTOR_LOAN_DEBIT = 'director_loan_debit';

    /** A held petty expense posted as recorded, to an account not allowed for petty expenses (S7b-3b). */
    public const ACCOUNT_NOT_CHOSEN = 'account_not_chosen';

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
