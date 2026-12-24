<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use Stancl\Tenancy\Database\Concerns\BelongsToTenant;

/**
 * An issued sales invoice (ADR 0036). Written only by App\Sales\InvoiceStore,
 * with its voucher; never changed or deleted, but credited (S4).
 *
 * @property string $id made by the counter or the browser: the idempotency key
 * @property string $tenant_id
 * @property string $company_id
 * @property string $branch_id
 * @property string $counter_id
 * @property string $financial_year_id
 * @property string $number
 * @property CarbonImmutable $document_date
 * @property CarbonImmutable $issued_at
 * @property string|null $party_id
 * @property string|null $buyer_name
 * @property string|null $buyer_gstin
 * @property string|null $buyer_address
 * @property string|null $delivery_address typed on the bill (Rule 46(f))
 * @property string|null $buyer_state_code
 * @property string|null $supplier_gstin
 * @property string $supplier_state_code
 * @property string $place_of_supply
 * @property bool $inter_state
 * @property bool $prices_include_tax
 * @property string|null $price_list_id
 * @property string $rounding none, 0.50 or 1.00
 * @property int|null $bill_discount_basis_points
 * @property int $bill_discount_paise
 * @property int $gross_paise
 * @property int $discount_paise
 * @property int $taxable_paise what GST is charged on, only
 * @property int $exempt_paise
 * @property int $nil_rated_paise
 * @property int $non_gst_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $cess_paise
 * @property int $round_off_paise
 * @property int $total_paise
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
 * @property-read Collection<int, SalesInvoiceLine> $lines
 * @property-read Collection<int, SalesInvoicePayment> $payments
 */
class SalesInvoice extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

    /** @return HasMany<SalesInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SalesInvoiceLine::class, 'invoice_id')->orderBy('line_no');
    }

    /** @return HasMany<SalesInvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SalesInvoicePayment::class, 'invoice_id')->orderBy('line_no');
    }

    protected function performUpdate(Builder $query): never
    {
        throw new LogicException('Issued invoices never change: credit them instead.');
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Issued invoices are never deleted: credit them instead.');
    }

    protected function casts(): array
    {
        return [
            'document_date' => 'immutable_date',
            'issued_at' => 'immutable_datetime',
            'inter_state' => 'boolean',
            'prices_include_tax' => 'boolean',
            'bill_discount_basis_points' => 'integer',
            'bill_discount_paise' => 'integer',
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
            'line_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
