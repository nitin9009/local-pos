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
 * One payment of an issued sales invoice (ADR 0040): what was applied to
 * the bill in one mode. A split payment is several rows. Written only by
 * App\Sales\InvoiceStore with the invoice; never changed or deleted.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $invoice_id
 * @property int $line_no
 * @property string $mode cash, upi, card, credit, or exchange: set against a credit note's refund (ADR 0041)
 * @property int $amount_paise what is applied to the bill
 * @property int|null $tendered_paise cash only: what was handed over; the change is never posted
 * @property string|null $party_id a credit row's party: the invoice's
 * @property string|null $credit_note_id an exchange row's credit note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SalesInvoicePayment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    /** The modes a bill is paid in at a counter. */
    public const MODES = ['cash', 'upi', 'card', 'credit'];

    /** In an exchange, the part of the new bill its credit note pays (ADR 0041). */
    public const EXCHANGE = 'exchange';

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
            'amount_paise' => 'integer',
            'tendered_paise' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
