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
 * What came back of one invoice line on a credit note (ADR 0041): its
 * quantity in the line's unit, and its share of the line's amounts, so
 * all of a line's returns add up to the line exactly. The rate and kind
 * are the line's. cost_paise is what the stock came back at.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $credit_note_id
 * @property int $line_no
 * @property string $invoice_line_id
 * @property string $item_id
 * @property string $variant_id
 * @property string $item_name
 * @property string|null $hsn_code
 * @property string $unit_id
 * @property string $uqc_code
 * @property string $quantity
 * @property string $factor
 * @property string $base_quantity what comes back in the base unit
 * @property int $unit_price_paise
 * @property string $tax_kind
 * @property string $tax_rate
 * @property string $cess_rate
 * @property int $gross_paise
 * @property int $line_discount_paise
 * @property int $bill_discount_paise
 * @property int $taxable_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $cess_paise
 * @property int $total_paise
 * @property int $cost_paise
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SalesCreditNoteLine extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $guarded = ['*'];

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
            'line_no' => 'integer',
            'unit_price_paise' => 'integer',
            'gross_paise' => 'integer',
            'line_discount_paise' => 'integer',
            'bill_discount_paise' => 'integer',
            'taxable_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'cess_paise' => 'integer',
            'total_paise' => 'integer',
            'cost_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
