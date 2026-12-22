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
 * One line of an issued sales invoice, with what it was taxed at: a later
 * rate change or a reprint never alters it (ADR 0036).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $invoice_id
 * @property int $line_no
 * @property string $item_id
 * @property string $variant_id
 * @property string|null $pack_id
 * @property string $item_name
 * @property string|null $hsn_code
 * @property string $unit_id
 * @property string $uqc_code
 * @property string $quantity numeric(15,3), as a string
 * @property string $factor numeric(15,3), pieces in the unit sold
 * @property int $unit_price_paise
 * @property int|null $mrp_paise
 * @property string $price_source a PriceSource value
 * @property bool $prices_include_tax
 * @property string $tax_rate_id
 * @property string $tax_rate_version_id
 * @property string $tax_kind taxable, exempt, nil_rated or non_gst, as billed
 * @property string $tax_rate numeric(7,4), the rate applied, without cess
 * @property string $cess_rate numeric(7,4)
 * @property int|null $slab_threshold_paise
 * @property string|null $rate_above numeric(7,4)
 * @property int|null $line_discount_basis_points
 * @property int $gross_paise
 * @property int $line_discount_paise
 * @property int $bill_discount_paise
 * @property int $taxable_paise the line's value after discount (a line without GST: its value)
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $cess_paise
 * @property int $total_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SalesInvoiceLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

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
            'line_no' => 'integer',
            'unit_price_paise' => 'integer',
            'mrp_paise' => 'integer',
            'prices_include_tax' => 'boolean',
            'slab_threshold_paise' => 'integer',
            'line_discount_basis_points' => 'integer',
            'gross_paise' => 'integer',
            'line_discount_paise' => 'integer',
            'bill_discount_paise' => 'integer',
            'taxable_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'cess_paise' => 'integer',
            'total_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
