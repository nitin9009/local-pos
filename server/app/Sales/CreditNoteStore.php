<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Device;
use App\Models\SalesCreditNote;
use App\Models\SalesCreditNoteLine;
use App\Models\SalesCreditNoteRefund;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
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
    public function __construct(private readonly ShopDetails $shop) {}

    /**
     * @param  list<Refund>  $refunds  already checked (SalesReturns::checkRefunds)
     * @param  string|null  $cashierId  a device's cashier (ADR 0044); a user is their own
     * @param  array{shop_name: string, shop_legal_name: string, shop_address: string, signatory_name: string}|null  $shop  as a device printed them
     */
    public function insert(CreditNoteDraft $draft, string $number, ?User $user, ?Device $device, CarbonImmutable $issuedAt, array $refunds, ?string $shiftId = null, ?string $cashierId = null, ?array $shop = null): SalesCreditNote
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A credit note is saved inside the transaction that numbers and posts it.');
        }

        if (($user === null) === ($device === null)) {
            throw new InvalidArgumentException('A credit note is issued by a user or by a device.');
        }

        $now = CarbonImmutable::now();
        $invoice = $draft->invoice;
        $tenant = $draft->company->tenant_id;

        // The counter's shift it was saved in (ADR 0042), if any, and the
        // shop's details as printed (ADR 0043).
        SalesCreditNote::query()->insert([
            ...self::noteRow($draft, $number, $user, $device, $issuedAt),
            'shift_id' => $shiftId,
            // Who issued it (ADR 0044): the signed-in user, or a device's cashier.
            'cashier_id' => $cashierId ?? $user?->id,
            ...($shop ?? $this->shop->columns($draft->company, $draft->branch)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        SalesCreditNoteLine::query()->insert(array_map(fn (array $row): array => [...$row, 'id' => (string) Str::uuid7(), 'created_at' => $now, 'updated_at' => $now], self::lineRows($draft)));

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

    /**
     * The note as the preview shows it (W2b): the same rows a save would
     * insert, in memory only, without a number. Never saved.
     */
    public static function unsaved(CreditNoteDraft $draft): SalesCreditNote
    {
        $note = (new SalesCreditNote)->forceFill(self::noteRow($draft, null, null, null, CarbonImmutable::now()));
        $note->setRelation('lines', new Collection(array_map(fn (array $row): SalesCreditNoteLine => (new SalesCreditNoteLine)->forceFill($row), self::lineRows($draft))));
        $note->setRelation('refunds', new Collection);

        return $note;
    }

    /** @return array<string, mixed> the note's row, without its timestamps */
    private static function noteRow(CreditNoteDraft $draft, ?string $number, ?User $user, ?Device $device, CarbonImmutable $issuedAt): array
    {
        return [
            'id' => $draft->id,
            'tenant_id' => $draft->company->tenant_id,
            'company_id' => $draft->company->id,
            'branch_id' => $draft->branch->id,
            'counter_id' => $draft->counter->id,
            'financial_year_id' => $draft->financialYearId,
            'number' => $number,
            'document_date' => $draft->documentDate,
            'issued_at' => $issuedAt,
            'invoice_id' => $draft->invoice->id,
            'party_id' => $draft->invoice->party_id,
            'buyer_name' => $draft->invoice->buyer_name,
            'buyer_gstin' => $draft->invoice->buyer_gstin,
            'buyer_address' => $draft->invoice->buyer_address,
            'buyer_state_code' => $draft->invoice->buyer_state_code,
            'supplier_gstin' => $draft->invoice->supplier_gstin,
            'supplier_state_code' => $draft->invoice->supplier_state_code,
            'place_of_supply' => $draft->invoice->place_of_supply,
            'inter_state' => $draft->invoice->inter_state,
            'rounding' => $draft->invoice->rounding,
            'gst_reduced' => $draft->gstReduced,
            'after_cutoff' => $draft->afterCutoff,
            'awaits_recipient_reversal' => $draft->awaitsRecipientReversal,
            'gross_paise' => $draft->tax->grossPaise,
            'discount_paise' => $draft->tax->discountPaise,
            'taxable_paise' => $draft->tax->taxablePaise,
            'exempt_paise' => $draft->tax->exemptPaise,
            'nil_rated_paise' => $draft->tax->nilRatedPaise,
            'non_gst_paise' => $draft->tax->nonGstPaise,
            'cgst_paise' => $draft->tax->cgstPaise,
            'sgst_paise' => $draft->tax->sgstPaise,
            'igst_paise' => $draft->tax->igstPaise,
            'cess_paise' => $draft->tax->cessPaise,
            'round_off_paise' => $draft->tax->roundOffPaise,
            'total_paise' => $draft->tax->totalPaise,
            'cost_paise' => $draft->costPaise(),
            'line_count' => count($draft->lines),
            'created_by' => $user?->id,
            'device_id' => $device?->id,
        ];
    }

    /** @return list<array<string, mixed>> each line's row, without its ID and timestamps */
    private static function lineRows(CreditNoteDraft $draft): array
    {
        return array_map(fn (CreditNoteDraftLine $line, int $index): array => [
            'tenant_id' => $draft->company->tenant_id,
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
        ], $draft->lines, array_keys($draft->lines));
    }
}
