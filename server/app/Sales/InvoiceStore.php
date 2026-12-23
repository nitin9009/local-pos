<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Device;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoicePayment;
use App\Models\User;
use App\Support\FieldErrors;
use App\Support\Rupees;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Saves a built invoice and its lines, exactly as built (ADR 0036). Only
 * the code that posts the invoice calls it, inside the transaction that
 * issues its number and posts its voucher (S3, W2, S7): an invoice is
 * never saved on its own. Each line keeps what it was taxed at, so a later
 * rate change or a reprint never alters it.
 *
 * Its payments are saved with it (ADR 0040 §3): they add up to its total
 * exactly, and a credit payment needs the bill's customer. The database
 * checks both too, here rather than at commit.
 *
 * In an exchange (ADR 0041), part of the bill is paid by its credit note:
 * a payment of mode "exchange" naming the note, which only SalesReturns
 * makes. The database checks that the note sets exactly that much against
 * this bill.
 */
final class InvoiceStore
{
    /** A bill split more ways than this is refused. */
    public const MAX_PAYMENTS = 20;

    public function __construct(private readonly ShopDetails $shop) {}

    /**
     * @param  list<Payment>  $payments
     * @param  array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null  $shop  what a device printed; the shop's details now when null
     *
     * @throws FieldErrors with a translated reason, under "payments"
     */
    public function insert(InvoiceDraft $draft, string $number, ?User $user, ?Device $device, CarbonImmutable $issuedAt, array $payments, ?string $shiftId = null, ?string $cashierId = null, ?array $shop = null): SalesInvoice
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An invoice is saved inside the transaction that numbers and posts it.');
        }

        if (($user === null) === ($device === null)) {
            throw new InvalidArgumentException('An invoice is issued by a user or by a device.');
        }

        self::checkPayments($payments, $draft->tax->totalPaise, $draft->party !== null);

        $now = CarbonImmutable::now();
        $tax = $draft->tax;
        $party = $draft->party;

        SalesInvoice::query()->insert([
            'id' => $draft->id,
            'tenant_id' => $draft->company->tenant_id,
            'company_id' => $draft->company->id,
            'branch_id' => $draft->branch->id,
            'counter_id' => $draft->counter->id,
            'financial_year_id' => $draft->financialYearId,
            'number' => $number,
            'document_date' => $draft->documentDate,
            'issued_at' => $issuedAt,
            'party_id' => $party?->id,
            'buyer_name' => $draft->buyerName(),
            'buyer_gstin' => $party?->gstin,
            'buyer_address' => $draft->buyerAddress(),
            'delivery_address' => $draft->buyer?->deliveryAddress,
            'buyer_state_code' => $draft->buyerStateCode(),
            'supplier_gstin' => $draft->company->gstin,
            'supplier_state_code' => $draft->company->state_code,
            'place_of_supply' => $draft->placeOfSupply,
            'inter_state' => $draft->interState,
            'prices_include_tax' => $draft->pricesIncludeTax,
            'price_list_id' => $draft->priceListId,
            'rounding' => $draft->rounding,
            'bill_discount_basis_points' => $draft->billDiscount?->basisPoints,
            'bill_discount_paise' => array_sum(array_map(fn (LineTax $line): int => $line->billDiscountPaise, $tax->lines)),
            'gross_paise' => $tax->grossPaise,
            'discount_paise' => $tax->discountPaise,
            'taxable_paise' => $tax->taxablePaise,
            'exempt_paise' => $tax->exemptPaise,
            'nil_rated_paise' => $tax->nilRatedPaise,
            'non_gst_paise' => $tax->nonGstPaise,
            'cgst_paise' => $tax->cgstPaise,
            'sgst_paise' => $tax->sgstPaise,
            'igst_paise' => $tax->igstPaise,
            'cess_paise' => $tax->cessPaise,
            'round_off_paise' => $tax->roundOffPaise,
            'total_paise' => $tax->totalPaise,
            'line_count' => count($draft->lines),
            'created_by' => $user?->id,
            'device_id' => $device?->id,
            // The counter's shift it was saved in (ADR 0042), if any.
            'shift_id' => $shiftId,
            // Who billed (ADR 0044): the signed-in user, or a device's cashier.
            'cashier_id' => $cashierId ?? $user?->id,
            // The shop's details as printed (ADR 0043): a copy shows them as
            // issued. A device's bill brings those it printed.
            ...($shop ?? $this->shop->columns($draft->company, $draft->branch)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        SalesInvoiceLine::query()->insert(array_map(fn (DraftLine $line, int $index): array => [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $draft->company->tenant_id,
            'invoice_id' => $draft->id,
            'line_no' => $index + 1,
            'item_id' => $line->item->id,
            'variant_id' => $line->variant->id,
            'pack_id' => $line->pack?->id,
            'item_name' => $line->name(),
            'hsn_code' => $line->item->hsn_code,
            'unit_id' => $line->unit->id,
            'uqc_code' => $line->unit->uqc_code,
            'quantity' => $line->quantity,
            'factor' => $line->factor,
            'unit_price_paise' => $line->price->pricePaise,
            'mrp_paise' => $line->pack === null ? $line->variant->mrp_paise : null,
            'price_source' => $line->price->source->value,
            // One basis per bill; a device's bill keeps what it printed.
            'prices_include_tax' => $draft->pricesIncludeTax,
            'tax_rate_id' => $line->item->tax_rate_id,
            'tax_rate_version_id' => $line->version->id,
            'tax_kind' => $line->tax->taxKind,
            'tax_rate' => $line->tax->rate,
            'cess_rate' => $line->tax->cessRate,
            // A line without GST has no slab (ADR 0035 §10).
            'slab_threshold_paise' => $line->tax->taxKind === 'taxable' ? $line->version->slab_threshold_paise : null,
            'rate_above' => $line->tax->taxKind === 'taxable' ? $line->version->rate_above : null,
            'line_discount_basis_points' => $line->discount?->basisPoints,
            'gross_paise' => $line->tax->grossPaise,
            'line_discount_paise' => $line->tax->lineDiscountPaise,
            'bill_discount_paise' => $line->tax->billDiscountPaise,
            'taxable_paise' => $line->tax->taxablePaise,
            'cgst_paise' => $line->tax->cgstPaise,
            'sgst_paise' => $line->tax->sgstPaise,
            'igst_paise' => $line->tax->igstPaise,
            'cess_paise' => $line->tax->cessPaise,
            'total_paise' => $line->tax->totalPaise,
            'created_at' => $now,
            'updated_at' => $now,
        ], $draft->lines, array_keys($draft->lines)));

        if ($payments !== []) {
            SalesInvoicePayment::query()->insert(array_map(fn (Payment $payment, int $index): array => [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $draft->company->tenant_id,
                'invoice_id' => $draft->id,
                'line_no' => $index + 1,
                'mode' => $payment->mode,
                'amount_paise' => $payment->amountPaise,
                'tendered_paise' => $payment->tenderedPaise,
                'party_id' => $payment->mode === 'credit' ? $party?->id : null,
                'credit_note_id' => $payment->mode === SalesInvoicePayment::EXCHANGE ? $payment->creditNoteId : null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $payments, array_keys($payments)));
        }

        // The database's own check, now rather than at commit.
        DB::statement('SET CONSTRAINTS public.sales_invoices_paid, public.sales_invoice_payments_paid IMMEDIATE');
        DB::statement('SET CONSTRAINTS public.sales_invoices_paid, public.sales_invoice_payments_paid DEFERRED');

        return SalesInvoice::query()->with(['lines', 'payments'])->findOrFail($draft->id);
    }

    /**
     * The payments come to the bill's total exactly, each above nil in a
     * known mode; cash tendered is at least its amount; credit only with
     * the bill's customer.
     *
     * @param  list<Payment>  $payments
     *
     * @throws FieldErrors
     */
    public static function checkPayments(array $payments, int $totalPaise, bool $hasCustomer): void
    {
        if (count($payments) > self::MAX_PAYMENTS) {
            throw FieldErrors::of('payments', (string) __('A bill can be split into at most 20 payments.'));
        }

        $paid = 0;

        foreach ($payments as $payment) {
            $exchange = $payment->mode === SalesInvoicePayment::EXCHANGE && $payment->creditNoteId !== null;

            if ((! $exchange && ! in_array($payment->mode, SalesInvoicePayment::MODES, true)) || $payment->amountPaise <= 0) {
                throw FieldErrors::of('payments', (string) __('Each payment needs a mode (cash, UPI, card or credit) and an amount above zero.'));
            }

            if ($payment->tenderedPaise !== null && ($payment->mode !== 'cash' || $payment->tenderedPaise < $payment->amountPaise)) {
                throw FieldErrors::of('payments', (string) __('Cash handed over can’t be less than the amount it pays.'));
            }

            if ($payment->mode === 'credit' && ! $hasCustomer) {
                throw FieldErrors::of('payments', (string) __('Choose the customer to sell on credit.'));
            }

            $paid += $payment->amountPaise;
        }

        if ($paid !== $totalPaise) {
            throw FieldErrors::of('payments', (string) __('The payments come to ₹:paid, but the bill is ₹:total. They must match exactly.', [
                'paid' => Rupees::fromPaise($paid),
                'total' => Rupees::fromPaise($totalPaise),
            ]));
        }
    }
}
