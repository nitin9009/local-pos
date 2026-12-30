<?php

declare(strict_types=1);

namespace App\Counter;

use App\Models\Counter;
use App\Models\FinancialYear;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Sales\DocumentKind;
use App\Sales\SalesReturns;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Support\FieldErrors;

/**
 * The bill a return is against, for the counter app (A7-0, ADR 0047
 * amendment "returns at the counter app"): found as the web counter finds
 * it (ReturnBills::invoice: `=` on the number, within the counter's
 * company, posted), and shaped so the counter can work the credit note
 * out itself with ReturnMath, print it and push it as format v1
 * (DeviceNoteData): each line as it was taxed, with what is left of it,
 * what earlier notes credited and refunded, what each mode may still
 * refund, and the bill's financial year for the s.34(2) cutoff.
 *
 * The buyer goes by name; their GSTIN, address and state only when the
 * bill names a GSTIN (Rule 53 prints them on the note). The customer
 * billed goes by ID only (`party_id`, A7-2a), so an exchange's new bill
 * bills the same customer. Never a phone, never a cost. Fixed queries,
 * whatever the bill's lines.
 */
final readonly class DeviceReturnBills
{
    public function __construct(
        private ReturnBills $bills,
        private SalesReturns $returns,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws FieldErrors under "number"
     */
    public function find(Counter $counter, string $typed): array
    {
        return $this->shaped($this->bills->invoice($counter, $typed));
    }

    /**
     * @return array<string, mixed>
     */
    private function shaped(SalesInvoice $invoice): array
    {
        $earlier = $this->returns->earlier($invoice);
        $lines = $invoice->lines->sortBy('line_no')->values();
        $year = FinancialYear::query()->findOrFail($invoice->financial_year_id, ['id', 'ends_on', 'annual_return_filed_on']);

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => $invoice->document_date->toDateString(),
            'document_kind' => DocumentKind::of(array_values(array_map(fn (SalesInvoiceLine $line): string => $line->tax_kind, $lines->all()))),
            'place_of_supply' => $invoice->place_of_supply,
            'inter_state' => $invoice->inter_state,
            'prices_include_tax' => $invoice->prices_include_tax,
            'rounding' => $invoice->rounding,
            'total_paise' => $invoice->total_paise,
            'year' => [
                'ends_on' => $year->ends_on->toDateString(),
                'annual_return_filed_on' => $year->annual_return_filed_on?->toDateString(),
            ],
            'buyer' => $this->buyer($invoice),
            'party_id' => $invoice->party_id,
            'lines' => array_values($lines->map(function (SalesInvoiceLine $line) use ($earlier): array {
                $sold = Quantity::toMilli($line->quantity);
                $returned = $earlier['returned'][$line->id] ?? 0;

                return [
                    'line_no' => $line->line_no,
                    'item_id' => $line->item_id,
                    'variant_id' => $line->variant_id,
                    'name' => $line->item_name,
                    'hsn_code' => $line->hsn_code,
                    'unit_id' => $line->unit_id,
                    'uqc_code' => $line->uqc_code,
                    'unit_price_paise' => $line->unit_price_paise,
                    'tax_kind' => $line->tax_kind,
                    'tax_rate' => Decimal::trim($line->tax_rate),
                    'cess_rate' => Decimal::trim($line->cess_rate),
                    'prices_include_tax' => $line->prices_include_tax,
                    'sold' => Quantity::fromMilli($sold),
                    'returned' => Quantity::fromMilli($returned),
                    'left' => Quantity::fromMilli(max($sold - $returned, 0)),
                    'gross_paise' => $line->gross_paise,
                    'line_discount_paise' => $line->line_discount_paise,
                    'bill_discount_paise' => $line->bill_discount_paise,
                    'taxable_paise' => $line->taxable_paise,
                    'cgst_paise' => $line->cgst_paise,
                    'sgst_paise' => $line->sgst_paise,
                    'igst_paise' => $line->igst_paise,
                    'cess_paise' => $line->cess_paise,
                    'total_paise' => $line->total_paise,
                ];
            })->all()),
            'earlier' => [
                'credited_paise' => $earlier['lines_paise'],
                'refunded_paise' => $earlier['total_paise'],
            ],
            'refundable' => $this->returns->refundable($invoice, $earlier['ids']),
        ];
    }

    /**
     * The buyer by name; GSTIN, address and state only for a registered one.
     *
     * @return array{name: string, gstin: string|null, address: string|null, state_code: string|null}|null
     */
    private function buyer(SalesInvoice $invoice): ?array
    {
        if ($invoice->party_id === null && $invoice->buyer_name === null) {
            return null;
        }

        $name = $invoice->buyer_name ?? Party::query()->whereKey($invoice->party_id)->value('name');
        $gstin = is_string($invoice->buyer_gstin) && trim($invoice->buyer_gstin) !== '' ? $invoice->buyer_gstin : null;

        return [
            'name' => is_string($name) ? $name : '',
            'gstin' => $gstin,
            'address' => $gstin === null ? null : $invoice->buyer_address,
            'state_code' => $gstin === null ? null : $invoice->buyer_state_code,
        ];
    }
}
