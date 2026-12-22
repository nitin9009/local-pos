<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Device;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\User;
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
 */
final class InvoiceStore
{
    public function insert(InvoiceDraft $draft, string $number, ?User $user, ?Device $device, CarbonImmutable $issuedAt): SalesInvoice
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An invoice is saved inside the transaction that numbers and posts it.');
        }

        if (($user === null) === ($device === null)) {
            throw new InvalidArgumentException('An invoice is issued by a user or by a device.');
        }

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
            'buyer_name' => $party?->name,
            'buyer_gstin' => $party?->gstin,
            'buyer_address' => $party === null ? null : self::address([$party->address, $party->city, $party->pin_code]),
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
            'prices_include_tax' => $line->item->prices_include_tax,
            'tax_rate_id' => $line->item->tax_rate_id,
            'tax_rate_version_id' => $line->version->id,
            'tax_kind' => $line->tax->taxKind,
            'tax_rate' => $line->tax->rate,
            'cess_rate' => $line->tax->cessRate,
            'slab_threshold_paise' => $line->version->slab_threshold_paise,
            'rate_above' => $line->version->rate_above,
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

        return SalesInvoice::query()->with('lines')->findOrFail($draft->id);
    }

    /**
     * @param  list<string|null>  $parts
     */
    private static function address(array $parts): ?string
    {
        $address = implode(', ', array_filter($parts, fn (?string $part): bool => $part !== null && trim($part) !== ''));

        return $address === '' ? null : $address;
    }
}
