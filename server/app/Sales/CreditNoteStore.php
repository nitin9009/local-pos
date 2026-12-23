<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Device;
use App\Models\SalesCreditNote;
use App\Models\SalesCreditNoteLine;
use App\Models\SalesCreditNoteRefund;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Saves a built credit note, its lines and its refunds, exactly as built
 * (ADR 0041). Only the code that posts the note calls it, inside the
 * transaction that numbers and posts it. The buyer, the place of supply
 * and the rounding are the invoice's, copied.
 *
 * The database checks, at commit, that the refunds add up to the total
 * and no invoice line comes back beyond what was sold; here they run at
 * once, except an exchange's, whose new bill is saved after the note.
 */
final class CreditNoteStore
{
    /**
     * @param  list<Refund>  $refunds  already checked (SalesReturns::checkRefunds)
     */
    public function insert(CreditNoteDraft $draft, string $number, ?User $user, ?Device $device, CarbonImmutable $issuedAt, array $refunds): SalesCreditNote
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A credit note is saved inside the transaction that numbers and posts it.');
        }

        if (($user === null) === ($device === null)) {
            throw new InvalidArgumentException('A credit note is issued by a user or by a device.');
        }

        $now = CarbonImmutable::now();
        $tax = $draft->tax;
        $invoice = $draft->invoice;
        $tenant = $draft->company->tenant_id;

        SalesCreditNote::query()->insert([
            'id' => $draft->id,
            'tenant_id' => $tenant,
            'company_id' => $draft->company->id,
            'branch_id' => $draft->branch->id,
            'counter_id' => $draft->counter->id,
            'financial_year_id' => $draft->financialYearId,
            'number' => $number,
            'document_date' => $draft->documentDate,
            'issued_at' => $issuedAt,
            'invoice_id' => $invoice->id,
            'party_id' => $invoice->party_id,
            'buyer_name' => $invoice->buyer_name,
            'buyer_gstin' => $invoice->buyer_gstin,
            'buyer_address' => $invoice->buyer_address,
            'buyer_state_code' => $invoice->buyer_state_code,
            'supplier_gstin' => $invoice->supplier_gstin,
            'supplier_state_code' => $invoice->supplier_state_code,
            'place_of_supply' => $invoice->place_of_supply,
            'inter_state' => $invoice->inter_state,
            'rounding' => $invoice->rounding,
            'gst_reduced' => $draft->gstReduced,
            'after_cutoff' => $draft->afterCutoff,
            'awaits_recipient_reversal' => $draft->awaitsRecipientReversal,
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
            'cost_paise' => $draft->costPaise(),
            'line_count' => count($draft->lines),
            'created_by' => $user?->id,
            'device_id' => $device?->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        SalesCreditNoteLine::query()->insert(array_map(fn (CreditNoteDraftLine $line, int $index): array => [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant,
            'credit_note_id' => $draft->id,
            'line_no' => $index + 1,
            'invoice_line_id' => $line->invoiceLine->id,
            'item_id' => $line->invoiceLine->item_id,
            'variant_id' => $line->invoiceLine->variant_id,
            'item_name' => $line->invoiceLine->item_name,
            'hsn_code' => $line->invoiceLine->hsn_code,
            'unit_id' => $line->invoiceLine->unit_id,
            'uqc_code' => $line->invoiceLine->uqc_code,
            'quantity' => $line->tax->quantity,
            'factor' => $line->invoiceLine->factor,
            'base_quantity' => $line->baseQuantity,
            'unit_price_paise' => $line->invoiceLine->unit_price_paise,
            'tax_kind' => $line->tax->taxKind,
            'tax_rate' => $line->invoiceLine->tax_rate,
            'cess_rate' => $line->invoiceLine->cess_rate,
            'gross_paise' => $line->tax->grossPaise,
            'line_discount_paise' => $line->tax->lineDiscountPaise,
            'bill_discount_paise' => $line->tax->billDiscountPaise,
            'taxable_paise' => $line->tax->taxablePaise,
            'cgst_paise' => $line->tax->cgstPaise,
            'sgst_paise' => $line->tax->sgstPaise,
            'igst_paise' => $line->tax->igstPaise,
            'cess_paise' => $line->tax->cessPaise,
            'total_paise' => $line->tax->totalPaise,
            'cost_paise' => $line->costPaise,
            'created_at' => $now,
            'updated_at' => $now,
        ], $draft->lines, array_keys($draft->lines)));

        if ($refunds !== []) {
            SalesCreditNoteRefund::query()->insert(array_map(fn (Refund $refund, int $index): array => [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant,
                'credit_note_id' => $draft->id,
                'line_no' => $index + 1,
                'mode' => $refund->mode,
                'amount_paise' => $refund->amountPaise,
                'party_id' => $refund->mode === 'credit' ? $invoice->party_id : null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $refunds, array_keys($refunds)));
        }

        // The database's own checks, now rather than at commit.
        $checks = 'public.sales_credit_notes_refunded, public.sales_credit_note_refunds_refunded, public.sales_credit_note_lines_returned';
        DB::statement("SET CONSTRAINTS {$checks} IMMEDIATE");
        DB::statement("SET CONSTRAINTS {$checks} DEFERRED");

        return SalesCreditNote::query()->with(['lines', 'refunds'])->findOrFail($draft->id);
    }
}
