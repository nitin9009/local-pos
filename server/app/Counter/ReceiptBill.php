<?php

declare(strict_types=1);

namespace App\Counter;

use App\Masters\DefaultMasters;
use App\Models\GstState;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoicePayment;
use App\Models\Unit;
use App\Sales\DocumentKind;
use App\Sales\DraftLine;
use App\Sales\InvoiceDraft;
use App\Support\Decimal;

/**
 * A bill as the counter's screen and receipt show it (packages/ui's
 * PreviewBill): from a draft for the preview, or from a saved invoice for
 * its receipt, the same shape either way. A saved invoice shows what was
 * stored, never worked out again. The buyer is shown as a B2B bill and
 * Rule 46(f) print it (W2a-2): name, GSTIN, address, delivery address and
 * state; null with no buyer.
 */
final class ReceiptBill
{
    /** @return array<string, mixed> */
    public static function ofDraft(InvoiceDraft $draft): array
    {
        $tax = $draft->tax;

        return self::shape(
            $draft->documentDate,
            [
                'name' => $draft->buyerName(),
                'gstin' => $draft->party?->gstin,
                'address' => $draft->buyerAddress(),
                'delivery_address' => $draft->buyer?->deliveryAddress,
                'state_code' => $draft->buyerStateCode(),
            ],
            $draft->placeOfSupply,
            $draft->interState,
            $draft->pricesIncludeTax,
            array_map(fn (DraftLine $line): array => [
                'variant_id' => $line->variant->id,
                'name' => $line->name(),
                'hsn' => $line->item->hsn_code,
                'uqc' => $line->unit->uqc_code,
                'unit' => DefaultMasters::shownSymbol($line->unit->system_key, $line->unit->symbol),
                'per_unit' => DefaultMasters::shownPerSymbol($line->unit->system_key, $line->unit->symbol),
                'quantity' => Decimal::trim($line->quantity),
                'tax_kind' => $line->tax->taxKind,
                'price_paise' => $line->price->pricePaise,
                'gross_paise' => $line->tax->grossPaise,
                'discount_paise' => $line->tax->lineDiscountPaise + $line->tax->billDiscountPaise,
                'taxable_paise' => $line->tax->taxablePaise,
                'rate' => Decimal::trim($line->tax->rate),
                'cess_rate' => Decimal::trim($line->tax->cessRate),
                'cgst_paise' => $line->tax->cgstPaise,
                'sgst_paise' => $line->tax->sgstPaise,
                'igst_paise' => $line->tax->igstPaise,
                'cess_paise' => $line->tax->cessPaise,
                'total_paise' => $line->tax->totalPaise,
            ], $draft->lines),
            [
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
            ],
        );
    }

    /**
     * A saved invoice, with its lines loaded (InvoiceStore returns it so).
     *
     * @return array<string, mixed>
     */
    public static function ofInvoice(SalesInvoice $invoice): array
    {
        $lines = $invoice->lines->sortBy('line_no')->values();
        $units = Unit::query()->whereIn('id', $lines->pluck('unit_id')->unique()->values()->all())->get()->keyBy('id');

        return self::shape(
            $invoice->document_date->toDateString(),
            [
                'name' => $invoice->buyer_name,
                'gstin' => $invoice->buyer_gstin,
                'address' => $invoice->buyer_address,
                'delivery_address' => $invoice->delivery_address,
                'state_code' => $invoice->buyer_state_code,
            ],
            $invoice->place_of_supply,
            $invoice->inter_state,
            $invoice->prices_include_tax,
            array_values($lines->map(function (SalesInvoiceLine $line) use ($units): array {
                /** @var Unit|null $unit */
                $unit = $units->get($line->unit_id);

                return [
                    'variant_id' => $line->variant_id,
                    'name' => $line->item_name,
                    'hsn' => $line->hsn_code,
                    'uqc' => $line->uqc_code,
                    'unit' => $unit === null ? $line->uqc_code : DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                    'per_unit' => $unit === null ? $line->uqc_code : DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
                    'quantity' => Decimal::trim($line->quantity),
                    'tax_kind' => $line->tax_kind,
                    'price_paise' => $line->unit_price_paise,
                    'gross_paise' => $line->gross_paise,
                    'discount_paise' => $line->line_discount_paise + $line->bill_discount_paise,
                    'taxable_paise' => $line->taxable_paise,
                    'rate' => Decimal::trim($line->tax_rate),
                    'cess_rate' => Decimal::trim($line->cess_rate),
                    'cgst_paise' => $line->cgst_paise,
                    'sgst_paise' => $line->sgst_paise,
                    'igst_paise' => $line->igst_paise,
                    'cess_paise' => $line->cess_paise,
                    'total_paise' => $line->total_paise,
                ];
            })->all()),
            [
                'gross_paise' => $invoice->gross_paise,
                'discount_paise' => $invoice->discount_paise,
                'taxable_paise' => $invoice->taxable_paise,
                'exempt_paise' => $invoice->exempt_paise,
                'nil_rated_paise' => $invoice->nil_rated_paise,
                'non_gst_paise' => $invoice->non_gst_paise,
                'cgst_paise' => $invoice->cgst_paise,
                'sgst_paise' => $invoice->sgst_paise,
                'igst_paise' => $invoice->igst_paise,
                'cess_paise' => $invoice->cess_paise,
                'round_off_paise' => $invoice->round_off_paise,
                'total_paise' => $invoice->total_paise,
            ],
        );
    }

    /**
     * A saved invoice, as the counter shows it and its receipt prints it.
     *
     * @return array<string, mixed>
     */
    public static function saved(SalesInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'bill' => self::ofInvoice($invoice),
            'payments' => self::payments($invoice),
        ];
    }

    /**
     * A saved invoice's payments, as its receipt prints them. An exchange's
     * row names the credit note it was set against (W2b-2).
     *
     * @return list<array{mode: string, amount_paise: int, tendered_paise: int|null, credit_note_number: string|null}>
     */
    public static function payments(SalesInvoice $invoice): array
    {
        $noteIds = array_values(array_filter($invoice->payments->pluck('credit_note_id')->all(), 'is_string'));
        $notes = $noteIds === [] ? [] : SalesCreditNote::query()->whereIn('id', $noteIds)->pluck('number', 'id')->all();

        return array_values($invoice->payments->sortBy('line_no')->map(fn (SalesInvoicePayment $payment): array => [
            'mode' => $payment->mode,
            'amount_paise' => $payment->amount_paise,
            'tendered_paise' => $payment->tendered_paise,
            'credit_note_number' => $payment->credit_note_id === null ? null : (string) ($notes[$payment->credit_note_id] ?? ''),
        ])->all());
    }

    /**
     * @param  array{name: string|null, gstin: string|null, address: string|null, delivery_address: string|null, state_code: string|null}  $buyer
     * @param  list<array<string, mixed>>  $lines  with each tax component
     * @param  array<string, int>  $totals
     * @return array<string, mixed>
     */
    private static function shape(string $date, array $buyer, string $placeOfSupply, bool $interState, bool $pricesIncludeTax, array $lines, array $totals): array
    {
        $summary = [];

        // Tax by rate, with exempt, nil-rated and non-GST lines apart from
        // a taxable 0%.
        foreach ($lines as $line) {
            $key = $line['rate'].'|'.$line['cess_rate'].'|'.$line['tax_kind'];
            $summary[$key] ??= ['rate' => $line['rate'], 'cess_rate' => $line['cess_rate'], 'tax_kind' => $line['tax_kind'], 'taxable_paise' => 0, 'cgst_paise' => 0, 'sgst_paise' => 0, 'igst_paise' => 0, 'cess_paise' => 0];

            foreach (['taxable_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'cess_paise'] as $part) {
                $summary[$key][$part] += $line[$part];
            }
        }

        $states = GstState::query()->whereIn('code', array_values(array_unique(array_filter([$placeOfSupply, $buyer['state_code']]))))->pluck('name', 'code');
        $buyerState = $buyer['state_code'];

        return [
            'date' => $date,
            'buyer' => $buyer['name'] === null && $buyer['gstin'] === null && $buyer['address'] === null && $buyer['delivery_address'] === null ? null : [
                'name' => $buyer['name'],
                'gstin' => $buyer['gstin'],
                'address' => $buyer['address'],
                'delivery_address' => $buyer['delivery_address'],
                'state' => $buyerState === null ? null : ['code' => $buyerState, 'name' => (string) ($states[$buyerState] ?? $buyerState)],
            ],
            // Each line's tax kind names the document (Rules 46, 46A, 49).
            'document_kind' => DocumentKind::of(array_map(fn (array $line): string => (string) $line['tax_kind'], $lines)),
            'place_of_supply' => ['code' => $placeOfSupply, 'name' => (string) ($states[$placeOfSupply] ?? $placeOfSupply)],
            'inter_state' => $interState,
            'prices_include_tax' => $pricesIncludeTax,
            'lines' => array_map(fn (array $line): array => [
                'variant_id' => $line['variant_id'],
                'name' => $line['name'],
                'hsn' => $line['hsn'],
                'uqc' => $line['uqc'],
                'unit' => $line['unit'],
                'per_unit' => $line['per_unit'],
                'quantity' => $line['quantity'],
                'tax_kind' => $line['tax_kind'],
                'price_paise' => $line['price_paise'],
                'gross_paise' => $line['gross_paise'],
                'discount_paise' => $line['discount_paise'],
                'taxable_paise' => $line['taxable_paise'],
                'rate' => $line['rate'],
                'cess_rate' => $line['cess_rate'],
                'tax_paise' => $line['cgst_paise'] + $line['sgst_paise'] + $line['igst_paise'] + $line['cess_paise'],
                'total_paise' => $line['total_paise'],
            ], $lines),
            'tax_summary' => array_values($summary),
            'totals' => $totals,
        ];
    }
}
