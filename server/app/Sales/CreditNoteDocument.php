<?php

declare(strict_types=1);

namespace App\Sales;

use App\Masters\DefaultMasters;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GstState;
use App\Models\SalesCreditNote;
use App\Models\SalesCreditNoteLine;
use App\Models\SalesCreditNoteRefund;
use App\Models\SalesInvoice;
use App\Models\SalesInvoicePayment;
use App\Models\Unit;
use App\Support\Decimal;

/**
 * A credit note as printed (CGST Rule 53(1A), ADR 0041 §1), from the stored
 * note, never worked out again: the supplier's name, address and GSTIN;
 * "Credit note" with its number and date; the recipient's name, address
 * and GSTIN if registered; the original invoice's number and date; the
 * taxable value, rate and tax credited per rate; and the signatory. A
 * financial credit note says "GST can't be reduced"; one against a bill of
 * supply says so with the bill's number. W2b prints it.
 *
 * Each line shows its gross and its share of the discounts (W2b-2), so it
 * adds up on paper; an exchange names the bill it was set against.
 */
final readonly class CreditNoteDocument
{
    public function __construct(private ShopDetails $shop) {}

    /** @return array<string, mixed> */
    public function of(SalesCreditNote $note): array
    {
        $note->loadMissing(['lines', 'refunds']);

        return $this->render($note, SalesInvoice::query()->findOrFail($note->invoice_id, ['id', 'number', 'document_date']));
    }

    /**
     * The note a draft would save, for the counter's preview: the same
     * particulars, with no number and no refunds yet.
     *
     * @return array<string, mixed>
     */
    public function ofDraft(CreditNoteDraft $draft): array
    {
        return $this->render(CreditNoteStore::unsaved($draft), $draft->invoice);
    }

    /** @return array<string, mixed> */
    private function render(SalesCreditNote $note, SalesInvoice $invoice): array
    {
        $company = Company::query()->findOrFail($note->company_id);
        $branch = Branch::query()->findOrFail($note->branch_id);
        $lines = $note->lines->sortBy('line_no')->values();
        $units = Unit::query()->whereIn('id', $lines->pluck('unit_id')->unique()->values()->all())->get()->keyBy('id');
        $states = GstState::query()->whereIn('code', array_values(array_unique(array_filter([$note->supplier_state_code, $note->place_of_supply, $note->buyer_state_code]))))->pluck('name', 'code');
        // As issued once saved (ADR 0043); a preview's are today's.
        $shop = $note->exists ? $this->shop->of($note, $company, $branch) : [...$this->shop->current($company, $branch), 'as_of_today' => false];
        // A note that reduces no GST and isn't after the cutoff is against a bill of supply.
        $againstBillOfSupply = ! $note->gst_reduced && ! $note->after_cutoff;
        $summary = [];

        foreach ($lines as $line) {
            $key = Decimal::trim($line->tax_rate).'|'.Decimal::trim($line->cess_rate).'|'.$line->tax_kind;
            $summary[$key] ??= ['rate' => Decimal::trim($line->tax_rate), 'cess_rate' => Decimal::trim($line->cess_rate), 'tax_kind' => $line->tax_kind, 'taxable_paise' => 0, 'cgst_paise' => 0, 'sgst_paise' => 0, 'igst_paise' => 0, 'cess_paise' => 0];

            foreach (['taxable_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'cess_paise'] as $part) {
                $summary[$key][$part] += $line->{$part};
            }
        }

        $notes = [];
        // An exchange's note is set against one new bill (ADR 0041 §9).
        $exchangedFor = $note->exists && $note->refunds->contains('mode', SalesInvoicePayment::EXCHANGE)
            ? SalesInvoice::query()->whereIn('id', SalesInvoicePayment::query()->where('credit_note_id', $note->id)->select('invoice_id'))->value('number')
            : null;

        if ($note->after_cutoff) {
            $notes[] = (string) __('GST can’t be reduced: this credit note is after the time allowed by section 34(2) of the CGST Act.');
        } elseif ($againstBillOfSupply) {
            $notes[] = (string) __('No GST: against bill of supply :number.', ['number' => $invoice->number]);
        }

        return [
            'title' => (string) __('Credit note'),
            'number' => $note->number,
            'date' => $note->document_date->toDateString(),
            'supplier' => [
                'name' => $shop['name'],
                'legal_name' => $shop['legal_name'],
                'address' => $shop['address'],
                'as_of_today' => $shop['as_of_today'],
                'gstin' => $note->supplier_gstin,
                'state' => ['code' => $note->supplier_state_code, 'name' => (string) ($states[$note->supplier_state_code] ?? $note->supplier_state_code)],
            ],
            // Rule 53(1A)(d): the recipient's GSTIN only if registered.
            'recipient' => $note->buyer_name === null && $note->buyer_gstin === null && $note->buyer_address === null ? null : [
                'name' => $note->buyer_name,
                'address' => $note->buyer_address,
                'gstin' => $note->buyer_gstin,
                'state' => $note->buyer_state_code === null ? null : ['code' => $note->buyer_state_code, 'name' => (string) ($states[$note->buyer_state_code] ?? $note->buyer_state_code)],
            ],
            'original' => [
                'number' => $invoice->number,
                'date' => $invoice->document_date->toDateString(),
                'bill_of_supply' => $againstBillOfSupply,
            ],
            'place_of_supply' => ['code' => $note->place_of_supply, 'name' => (string) ($states[$note->place_of_supply] ?? $note->place_of_supply)],
            'inter_state' => $note->inter_state,
            'gst_reduced' => $note->gst_reduced,
            'notes' => $notes,
            'lines' => array_values($lines->map(function (SalesCreditNoteLine $line) use ($units): array {
                /** @var Unit|null $unit */
                $unit = $units->get($line->unit_id);

                return [
                    'name' => $line->item_name,
                    'hsn' => $line->hsn_code,
                    'quantity' => Decimal::trim($line->quantity),
                    'unit' => $unit === null ? $line->uqc_code : DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                    'per_unit' => $unit === null ? $line->uqc_code : DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
                    'uqc' => $line->uqc_code,
                    'price_paise' => $line->unit_price_paise,
                    'gross_paise' => $line->gross_paise,
                    'discount_paise' => $line->line_discount_paise + $line->bill_discount_paise,
                    'tax_kind' => $line->tax_kind,
                    'rate' => Decimal::trim($line->tax_rate),
                    'taxable_paise' => $line->taxable_paise,
                    'tax_paise' => $line->cgst_paise + $line->sgst_paise + $line->igst_paise + $line->cess_paise,
                    'total_paise' => $line->total_paise,
                ];
            })->all()),
            'tax_summary' => array_values($summary),
            'totals' => [
                'taxable_paise' => $note->taxable_paise,
                'exempt_paise' => $note->exempt_paise,
                'nil_rated_paise' => $note->nil_rated_paise,
                'non_gst_paise' => $note->non_gst_paise,
                'cgst_paise' => $note->cgst_paise,
                'sgst_paise' => $note->sgst_paise,
                'igst_paise' => $note->igst_paise,
                'cess_paise' => $note->cess_paise,
                'round_off_paise' => $note->round_off_paise,
                'total_paise' => $note->total_paise,
            ],
            'refunds' => array_values($note->refunds->sortBy('line_no')->map(fn (SalesCreditNoteRefund $refund): array => [
                'mode' => $refund->mode,
                'amount_paise' => $refund->amount_paise,
            ])->all()),
            'exchanged_for' => is_string($exchangedFor) ? $exchangedFor : null,
            'signatory' => $shop['signatory'],
        ];
    }
}
