<?php

declare(strict_types=1);

namespace App\Counter;

use App\Masters\DefaultMasters;
use App\Models\Counter;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\Unit;
use App\Sales\DocumentKind;
use App\Sales\SalesReturns;
use App\Settings\DocumentNumbering;
use App\Settings\SeriesFormat;
use App\Settings\Settings;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Support\FieldErrors;
use InvalidArgumentException;

/**
 * Finds the bill a return is against at a web counter (W2b, ADR 0041), by
 * its number, within the counter's company only:
 *
 *  - by `=` on the number (ADR 0014: leakproof under row-level security),
 *    as typed, in capitals and in small letters;
 *  - each also with this counter's prefix in front: its invoice and bill of
 *    supply formats up to {CTR} and the separator after it ("WEB1/"), so
 *    "2627/00005" and "b2627/0001" are found at WEB1. Another counter's
 *    bill is found by its whole number.
 *
 * Another company's bill is "not found", as a bill that doesn't exist. A
 * bill not yet in the books (a device's bill waiting for S7b) is refused
 * with S4's reason. The answer names the bill's customer by name only.
 *
 * The counter app finds a bill the same way (invoice()), and gets it in
 * its own shape (DeviceReturnBills, A7-0).
 */
final readonly class ReturnBills
{
    /** A typed number longer than any number can be is not looked up. */
    private const MAX_TYPED = 32;

    public function __construct(
        private SalesReturns $returns,
        private Settings $settings,
    ) {}

    /**
     * The bill with that number, as the return screen shows it.
     *
     * @return array<string, mixed>
     *
     * @throws FieldErrors under "number"
     */
    public function find(Counter $counter, string $typed): array
    {
        return $this->shown($this->invoice($counter, $typed));
    }

    /**
     * The posted bill with that number, with its lines and payments.
     *
     * @throws FieldErrors under "number"
     */
    public function invoice(Counter $counter, string $typed): SalesInvoice
    {
        $counter->loadMissing('branch.company');
        $text = (string) preg_replace('/\s+/', '', $typed);

        if ($text === '' || strlen($text) > self::MAX_TYPED || preg_match('/^[A-Za-z0-9\/-]+$/', $text) !== 1) {
            throw FieldErrors::of('number', (string) __('Type the bill’s number, as printed on it.'));
        }

        $invoice = SalesInvoice::query()
            ->with(['lines', 'payments'])
            ->where('company_id', $counter->branch->company_id)
            ->whereIn('number', $this->candidates($counter, $text))
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->first();

        if ($invoice === null) {
            throw FieldErrors::of('number', (string) __('No bill :number was found for this company.', ['number' => strtoupper($text)]));
        }

        if (! $this->returns->isPosted($invoice)) {
            throw FieldErrors::of('number', (string) __('This bill isn’t in the books yet, so it can’t be returned. Try again once it is posted.'));
        }

        return $invoice;
    }

    /**
     * The numbers to look for: what was typed, in capitals and in small
     * letters, each as it is and with this counter's prefix.
     *
     * @return list<string>
     */
    private function candidates(Counter $counter, string $text): array
    {
        $forms = array_values(array_unique([$text, strtoupper($text), strtolower($text)]));
        $found = $forms;

        foreach ($this->prefixes($counter) as $prefix) {
            foreach ($forms as $form) {
                if (! str_starts_with(strtoupper($form), strtoupper($prefix))) {
                    $found[] = $prefix.$form;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * This counter's prefix in its invoice and bill of supply formats: up to
     * {CTR} and the "/" or "-" after it, with the codes filled in. A format
     * without {CTR} gives none.
     *
     * @return list<string>
     */
    private function prefixes(Counter $counter): array
    {
        $prefixes = [];

        foreach (['sales_invoice', 'bill_of_supply'] as $docType) {
            try {
                $parts = SeriesFormat::parse((string) $this->settings->get(DocumentNumbering::FORMAT_KEYS[$docType], $counter));
            } catch (InvalidArgumentException) {
                continue;
            }

            $prefix = '';

            foreach ($parts as $i => [$kind, $text]) {
                if ($kind === 'fy' || $kind === 'fy_dash' || $kind === 'seq') {
                    break;
                }

                $prefix .= match ($kind) {
                    'br' => $counter->branch->code,
                    'ctr' => (string) $counter->code,
                    default => (string) $text,
                };

                if ($kind === 'ctr') {
                    $next = $parts[$i + 1] ?? null;
                    $separator = $next !== null && $next[0] === 'literal' ? substr((string) $next[1], 0, 1) : '';
                    $prefix .= in_array($separator, ['/', '-'], true) ? $separator : '';
                    $prefixes[] = $prefix;

                    break;
                }
            }
        }

        return array_values(array_unique(array_filter($prefixes, fn (string $prefix): bool => $prefix !== '' && $prefix !== '/' && $prefix !== '-')));
    }

    /**
     * The bill as the return screen shows it: each line with what was sold,
     * what has come back and what is left, in the line's unit; what each
     * mode may still refund; and the customer by name only.
     *
     * @return array<string, mixed>
     */
    private function shown(SalesInvoice $invoice): array
    {
        $history = $this->returns->history($invoice);
        $lines = $invoice->lines->sortBy('line_no')->values();
        $units = Unit::query()->whereIn('id', $lines->pluck('unit_id')->unique()->values()->all())->get()->keyBy('id');
        $customer = null;

        if ($invoice->party_id !== null) {
            $name = $invoice->buyer_name ?? Party::query()->whereKey($invoice->party_id)->value('name');
            $customer = ['name' => is_string($name) ? $name : ''];
        }

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'date' => $invoice->document_date->toDateString(),
            'document_kind' => DocumentKind::of(array_values(array_map(fn (SalesInvoiceLine $line): string => $line->tax_kind, $lines->all()))),
            'total_paise' => $invoice->total_paise,
            'customer' => $customer,
            'lines' => array_values($lines->map(function (SalesInvoiceLine $line) use ($units, $history): array {
                /** @var Unit|null $unit */
                $unit = $units->get($line->unit_id);
                $sold = Quantity::toMilli($line->quantity);
                $returned = $history['returned'][$line->id] ?? 0;

                return [
                    'id' => $line->id,
                    'name' => $line->item_name,
                    'unit' => $unit === null ? $line->uqc_code : DefaultMasters::shownSymbol($unit->system_key, $unit->symbol),
                    'per_unit' => $unit === null ? $line->uqc_code : DefaultMasters::shownPerSymbol($unit->system_key, $unit->symbol),
                    'decimals' => $unit === null ? 3 : $unit->decimals,
                    'tax_kind' => $line->tax_kind,
                    'rate' => Decimal::trim($line->tax_rate),
                    'total_paise' => $line->total_paise,
                    'sold' => Quantity::fromMilli($sold),
                    'returned' => Quantity::fromMilli($returned),
                    'left' => Quantity::fromMilli(max($sold - $returned, 0)),
                ];
            })->all()),
            'refundable' => $history['refundable'],
        ];
    }
}
