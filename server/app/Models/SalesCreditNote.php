<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * A credit note against one sales invoice (ADR 0041, CGST Rule 53).
 * Written only by App\Sales\CreditNoteStore, with its voucher; never
 * changed or deleted. The buyer, the place of supply and the rounding are
 * the invoice's.
 *
 * @property string $id made by the counter or the browser: the idempotency key
 * @property string $tenant_id
 * @property string $company_id the invoice's
 * @property string $branch_id the returning counter's
 * @property string $counter_id
 * @property string $financial_year_id the note's own
 * @property string $number
 * @property CarbonImmutable $document_date
 * @property CarbonImmutable $issued_at
 * @property string $invoice_id
 * @property string|null $party_id
 * @property string|null $buyer_name
 * @property string|null $buyer_gstin
 * @property string|null $buyer_address
 * @property string|null $buyer_state_code
 * @property string|null $supplier_gstin
 * @property string $supplier_state_code
 * @property string $place_of_supply
 * @property bool $inter_state
 * @property string $rounding none, 0.50 or 1.00: the invoice's
 * @property bool $gst_reduced false after the s.34(2) cutoff, and against a bill of supply
 * @property bool $after_cutoff a financial credit note: "GST can't be reduced"
 * @property bool $awaits_recipient_reversal a GST note to a registered buyer (s.34(2) proviso)
 * @property int $gross_paise
 * @property int $discount_paise
 * @property int $taxable_paise
 * @property int $exempt_paise
 * @property int $nil_rated_paise
 * @property int $non_gst_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $cess_paise
 * @property int $round_off_paise
 * @property int $total_paise
 * @property int $cost_paise what the stock came back at
 * @property int $line_count
 * @property string|null $created_by
 * @property string|null $shop_name trade name as printed (ADR 0043); null if saved before S8
 * @property string|null $shop_legal_name
 * @property string|null $shop_address
 * @property string|null $signatory_name
 * @property string|null $shift_id the counter shift it was saved in (ADR 0042)
 * @property string|null $cashier_id who billed: the signed-in user, or a device's PIN session cashier (ADR 0044)
 * @property string|null $device_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read SalesInvoice $invoice
 * @property-read Collection<int, SalesCreditNoteLine> $lines
 * @property-read Collection<int, SalesCreditNoteRefund> $refunds
 */
class SalesCreditNote extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return BelongsTo<SalesInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'invoice_id');
    }

    /** @return HasMany<SalesCreditNoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SalesCreditNoteLine::class, 'credit_note_id')->orderBy('line_no');
    }

    /** @return HasMany<SalesCreditNoteRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(SalesCreditNoteRefund::class, 'credit_note_id')->orderBy('line_no');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Issued credit notes never change.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Issued credit notes are never deleted.');
    }

    protected function casts(): array
    {
        return [
            'document_date' => 'immutable_date',
            'issued_at' => 'immutable_datetime',
            'inter_state' => 'boolean',
            'gst_reduced' => 'boolean',
            'after_cutoff' => 'boolean',
            'awaits_recipient_reversal' => 'boolean',
            'gross_paise' => 'integer',
            'discount_paise' => 'integer',
            'taxable_paise' => 'integer',
            'exempt_paise' => 'integer',
            'nil_rated_paise' => 'integer',
            'non_gst_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'cess_paise' => 'integer',
            'round_off_paise' => 'integer',
            'total_paise' => 'integer',
            'cost_paise' => 'integer',
            'line_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
