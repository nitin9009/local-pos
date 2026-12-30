<?php

declare(strict_types=1);

namespace App\Sales;

use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\SalesCreditNote;
use App\Models\SalesCreditNoteLine;
use App\Models\SalesCreditNoteRefund;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SalesInvoicePayment;
use App\Models\StockMove;
use App\Models\Unit;
use App\Models\Voucher;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Ratio;
use App\Support\Refusals;
use App\Support\Rupees;
use App\Tax\TaxRates;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Builds a credit note against one invoice (ADR 0041), refusing what a
 * save would refuse, with reasons by field. Called inside the transaction
 * that numbers, saves and posts the note: the invoice is held first, so
 * two returns of the same bill never both pass the check of what is left.
 *
 *  - The invoice is the counter's company's (another branch of it is
 *    fine), in the books already, and dated on or before the note.
 *  - No line comes back beyond what is left of it, over all notes; the
 *    database checks that too, at commit.
 *  - The amounts come from ReturnMath, with the invoice's rounding; GST is
 *    reduced unless the note is after the s.34(2) cutoff (a financial
 *    credit note) or against a bill of supply.
 *  - Stock comes back at the sale's own cost: each variant's share of what
 *    the sale's voucher moved out, by running total in the base unit.
 *  - The note stays within the return limit, and each mode's refund within
 *    what the bill took in it less earlier refunds, unless the person may
 *    approve beyond (refunds()).
 *
 * The checks a counter app runs offline too (gstFor, quantityProblem,
 * overLimit, refundProblem) are pure, by key: buildReturn in
 * packages/ui/src/calc ports them, and both run the cases in
 * tests/Fixtures/return-builder.json (A7-1a, ADR 0047 §18).
 *
 * preview() works the same note out for the counter's screen without the
 * lock and without writing anything: no transaction, no advisory lock, no
 * insert, update or sequence. Its answer may be overtaken by another
 * return of the bill; the save checks again under the lock.
 */
final readonly class SalesReturns
{
    /** Advisory locks on an invoice's returns (two-key form, its own class). */
    public const RETURNS_LOCK_CLASS = 7216;

    /** A return split more ways than this is refused, as a bill is. */
    public const MAX_REFUNDS = 20;

    public function __construct(private DatabaseManager $db) {}

    /**
     * The note to save, with the invoice held to the commit.
     *
     * @throws FieldErrors with translated reasons, by field
     */
    public function build(ReturnRequest $request, ReturnLimits $limits): CreditNoteDraft
    {
        if ($this->db->connection()->transactionLevel() === 0) {
            throw new LogicException('A credit note is built inside the transaction that numbers, saves and posts it.');
        }

        return $this->draft($request, $limits, true);
    }

    /**
     * The note as it would be saved now, read only: nothing is locked or
     * written (W2b's preview).
     *
     * @throws FieldErrors with translated reasons, by field
     */
    public function preview(ReturnRequest $request, ReturnLimits $limits): CreditNoteDraft
    {
        return $this->draft($request, $limits, false);
    }

    /**
     * What has come back of each line of $invoice so far, in thousandths
     * of the line's unit, and what is left to refund in each mode it was
     * paid in: one query each for its notes, their lines and their refunds.
     *
     * @return array{returned: array<string, int>, refundable: array<string, int>}
     */
    public function history(SalesInvoice $invoice): array
    {
        $earlier = SalesCreditNote::query()->where('invoice_id', $invoice->id)->pluck('id')->all();
        $returned = [];

        if ($earlier !== []) {
            foreach (SalesCreditNoteLine::query()->whereIn('credit_note_id', $earlier)->get(['invoice_line_id', 'quantity']) as $line) {
                $returned[$line->invoice_line_id] = ($returned[$line->invoice_line_id] ?? 0) + Quantity::toMilli($line->quantity);
            }
        }

        return ['returned' => $returned, 'refundable' => $this->refundable($invoice, array_values(array_map('strval', $earlier)))];
    }

    /** Whether $invoice is in the books: a device's bill waits for S7b until it is posted. */
    public function isPosted(SalesInvoice $invoice): bool
    {
        return Voucher::query()
            ->where('company_id', $invoice->company_id)
            ->where('source_type', 'sales_invoice')
            ->where('source_id', $invoice->id)
            ->where('action', 'post')
            ->exists();
    }

    /**
     * What earlier credit notes took back of $invoice: each line's
     * quantity in thousandths of its unit, their lines' value and their
     * totals. Two queries.
     *
     * @return array{ids: list<string>, returned: array<string, int>, lines_paise: int, total_paise: int}
     */
    public function earlier(SalesInvoice $invoice): array
    {
        $notes = SalesCreditNote::query()->where('invoice_id', $invoice->id)->get(['id', 'total_paise']);
        $lines = $notes->isEmpty() ? collect() : SalesCreditNoteLine::query()
            ->whereIn('credit_note_id', $notes->pluck('id')->all())
            ->get(['invoice_line_id', 'quantity', 'total_paise']);
        $returned = [];

        foreach ($lines as $line) {
            $returned[$line->invoice_line_id] = ($returned[$line->invoice_line_id] ?? 0) + Quantity::toMilli($line->quantity);
        }

        return [
            'ids' => array_values(array_map(fn (SalesCreditNote $note): string => $note->id, $notes->all())),
            'returned' => $returned,
            'lines_paise' => (int) $lines->sum('total_paise'),
            'total_paise' => (int) $notes->sum('total_paise'),
        ];
    }

    /**
     * Whether a credit note dated $date reduces GST on $invoice (ADR 0041
     * §4), and whether it is after the s.34(2) cutoff. A bill of supply's
     * return does neither. One query.
     *
     * @return array{0: bool, 1: bool} reduces GST, after the cutoff
     */
    public function gstOf(SalesInvoice $invoice, string $date): array
    {
        $kind = DocumentKind::of(array_values(array_map(fn (SalesInvoiceLine $line): string => $line->tax_kind, $invoice->lines->all())));

        if ($kind === DocumentKind::BILL_OF_SUPPLY) {
            return [false, false];
        }

        $year = FinancialYear::query()->findOrFail($invoice->financial_year_id);

        return self::gstFor($kind, $date, $year->ends_on->toDateString(), $year->annual_return_filed_on?->toDateString());
    }

    /**
     * Whether a note dated $date reduces GST on a bill of $kind, and whether
     * it is after the s.34(2) cutoff, given the bill's financial year. Pure.
     *
     * @return array{0: bool, 1: bool} reduces GST, after the cutoff
     */
    public static function gstFor(string $kind, string $date, string $yearEndsOn, ?string $annualReturnFiledOn): array
    {
        if ($kind === DocumentKind::BILL_OF_SUPPLY) {
            return [false, false];
        }

        $reduces = CreditNoteCutoff::reducesGst($date, $yearEndsOn, $annualReturnFiledOn);

        return [$reduces, ! $reduces];
    }

    /**
     * What is wrong with asking for $milli of a line with $leftMilli left,
     * in thousandths of its unit, if anything: `enter_quantity`,
     * `all_back` or `more_than_left`. Pure.
     */
    public static function quantityProblem(int $milli, int $leftMilli): ?string
    {
        return match (true) {
            $milli <= 0 => 'enter_quantity',
            $leftMilli <= 0 => 'all_back',
            $milli > $leftMilli => 'more_than_left',
            default => null,
        };
    }

    /** Whether a note of $totalPaise is above the return limit. Pure. */
    public static function overLimit(int $totalPaise, ReturnLimits $limits): bool
    {
        return $totalPaise > $limits->maxReturnPaise;
    }

    /**
     * What is wrong with $refunds for a note of $totalPaise, if anything,
     * and the mode it names: `too_many_parts`, `bad_refund`,
     * `credit_without_customer`, `refunds_dont_match` or `over_mode_cap`.
     * Pure.
     *
     * @param  list<Refund>  $refunds
     * @param  array<string, int>  $refundable  what each mode may still refund
     * @return array{0: string, 1: string|null}|null
     */
    public static function refundProblem(array $refunds, int $totalPaise, array $refundable, bool $hasCustomer, ReturnLimits $limits, bool $exchange = false): ?array
    {
        if (count($refunds) > self::MAX_REFUNDS) {
            return ['too_many_parts', null];
        }

        $by = [];
        $paid = 0;

        foreach ($refunds as $refund) {
            $allowed = in_array($refund->mode, SalesInvoicePayment::MODES, true) || ($exchange && $refund->mode === SalesInvoicePayment::EXCHANGE);

            if (! $allowed || $refund->amountPaise <= 0) {
                return ['bad_refund', null];
            }

            if ($refund->mode === 'credit' && ! $hasCustomer) {
                return ['credit_without_customer', null];
            }

            $by[$refund->mode] = ($by[$refund->mode] ?? 0) + $refund->amountPaise;
            $paid += $refund->amountPaise;
        }

        if ($paid !== $totalPaise) {
            return ['refunds_dont_match', null];
        }

        if ($limits->mayExceedModeCaps) {
            return null;
        }

        foreach ($by as $mode => $amount) {
            if ($mode !== SalesInvoicePayment::EXCHANGE && $amount > ($refundable[$mode] ?? 0)) {
                return ['over_mode_cap', $mode];
            }
        }

        return null;
    }

    /**
     * The note's amounts by ReturnMath: each line's share of what was sold,
     * by running total over every note of the bill, rounded by the bill's
     * rule. Pure, given what earlier() found.
     *
     * @param  list<array{0: SalesInvoiceLine, 1: int}>  $asked  each line and what comes back, in thousandths
     * @param  array{ids: list<string>, returned: array<string, int>, lines_paise: int, total_paise: int}  $earlier
     *
     * @throws LogicException when earlier notes refunded more than their share
     */
    public static function returnTax(SalesInvoice $invoice, array $asked, array $earlier, bool $reducesGst): ReturnTax
    {
        $returned = $earlier['returned'];
        $inputs = [];

        foreach ($asked as [$line, $milli]) {
            $inputs[] = new ReturnLineInput(
                soldQuantity: Decimal::trim($line->quantity),
                returnedBefore: Quantity::fromMilli($returned[$line->id] ?? 0),
                quantity: Quantity::fromMilli($milli),
                taxKind: $line->tax_kind,
                pricesIncludeTax: $line->prices_include_tax,
                grossPaise: $line->gross_paise,
                lineDiscountPaise: $line->line_discount_paise,
                billDiscountPaise: $line->bill_discount_paise,
                taxablePaise: $line->taxable_paise,
                cgstPaise: $line->cgst_paise,
                sgstPaise: $line->sgst_paise,
                igstPaise: $line->igst_paise,
                cessPaise: $line->cess_paise,
            );
        }

        $completes = true;

        foreach ($invoice->lines as $line) {
            $back = ($returned[$line->id] ?? 0) + (self::askedMilli($asked, $line->id) ?? 0);

            if ($back < Quantity::toMilli($line->quantity)) {
                $completes = false;
            }
        }

        return ReturnMath::calculate(
            $inputs,
            $invoice->rounding,
            $reducesGst,
            $earlier['lines_paise'],
            $earlier['total_paise'],
            $completes,
            $invoice->total_paise,
        );
    }

    /**
     * @throws FieldErrors
     */
    private function draft(ReturnRequest $request, ReturnLimits $limits, bool $lock): CreditNoteDraft
    {
        $connection = $this->db->connection();

        if (! Str::isUuid($request->id)) {
            throw new InvalidArgumentException('A credit note is identified by a UUID.');
        }

        $counter = $request->counter;
        $counter->loadMissing('branch.company');
        $branch = $counter->branch;
        $company = $branch->company ?? throw new LogicException('A branch belongs to a company.');

        if (! Str::isUuid($request->invoiceId)) {
            throw FieldErrors::of('invoice_id', (string) __('Find the bill the goods were sold on.'));
        }

        // Held to the commit: another return of this bill waits here.
        if ($lock) {
            $connection->select('SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))', [self::RETURNS_LOCK_CLASS, $request->invoiceId]);
        }

        $invoice = SalesInvoice::query()->with(['lines', 'payments'])->find($request->invoiceId)
            ?? throw FieldErrors::of('invoice_id', (string) __('Find the bill the goods were sold on.'));

        $this->checkInvoice($invoice, $company, $counter->archived_at !== null || $branch->archived_at !== null);
        $date = $this->noteDate($request->documentDate, $invoice);
        $year = FinancialYear::query()
            ->where('company_id', $company->id)
            ->where('starts_on', '<=', $date)
            ->where('ends_on', '>=', $date)
            ->first() ?? throw FieldErrors::of('document_date', (string) __('No financial year of this company covers the credit note’s date.'));

        $earlier = $this->earlier($invoice);
        $returned = $earlier['returned'];
        $asked = $this->askedLines($request, $invoice, $returned);
        [$reducesGst, $afterCutoff] = $this->gstOf($invoice, $date);

        try {
            $tax = self::returnTax($invoice, $asked, $earlier, $reducesGst);
        } catch (LogicException) {
            // Earlier notes (a counter app's, posted as printed) refunded more
            // than their share: what is left can't be worked out by the rule.
            throw FieldErrors::of('lines', (string) __('This bill’s earlier credit notes refunded more than their share, so the rest can’t be worked out here. Ask an Admin to look at its credit notes.'));
        }

        if (self::overLimit($tax->totalPaise, $limits)) {
            throw FieldErrors::of('lines', (string) __('This return is above your limit of ₹:limit. Ask someone with a higher return limit.', [
                'limit' => Rupees::shown($limits->maxReturnPaise),
            ]));
        }

        $lines = $this->withCost($invoice, $asked, $returned, $tax->lines);

        return new CreditNoteDraft(
            id: $request->id,
            invoice: $invoice,
            company: $company,
            branch: $branch,
            counter: $counter,
            financialYearId: $year->id,
            documentDate: $date,
            gstReduced: $reducesGst,
            afterCutoff: $afterCutoff,
            // s.34(2) proviso: only a note that reduces tax has input tax
            // credit for the buyer to reverse (ADR 0041, amended for S8).
            awaitsRecipientReversal: $reducesGst && $invoice->buyer_gstin !== null
                && $tax->cgstPaise + $tax->sgstPaise + $tax->igstPaise + $tax->cessPaise > 0,
            tax: $tax,
            lines: $lines,
            refundable: $this->refundable($invoice, $earlier['ids']),
        );
    }

    /**
     * The refunds come to the note's total exactly, each above nil in a
     * known mode; credit only back to the bill's customer; and no mode
     * beyond what the bill took in it, less earlier refunds, unless the
     * person may approve beyond. "exchange" only from an exchange, never
     * capped: it is spent on the new bill.
     *
     * @param  list<Refund>  $refunds
     *
     * @throws FieldErrors under "refunds"
     */
    public function checkRefunds(CreditNoteDraft $draft, array $refunds, ReturnLimits $limits, bool $exchange = false): void
    {
        $problem = self::refundProblem($refunds, $draft->tax->totalPaise, $draft->refundable, $draft->invoice->party_id !== null, $limits, $exchange);

        if ($problem === null) {
            return;
        }

        [$key, $mode] = $problem;
        $paid = array_sum(array_map(fn (Refund $refund): int => $refund->amountPaise, $refunds));

        throw FieldErrors::of('refunds', match ($key) {
            'too_many_parts' => (string) __('A return can be refunded in at most 20 parts.'),
            'bad_refund' => (string) __('Each refund needs a mode (cash, UPI, card or the customer’s account) and an amount above zero.'),
            'credit_without_customer' => (string) __('Only a bill with a customer can be refunded to the customer’s account.'),
            'refunds_dont_match' => (string) __('The refunds come to ₹:paid, but the credit note is ₹:total. They must match exactly.', [
                'paid' => Rupees::fromPaise($paid),
                'total' => Rupees::fromPaise($draft->tax->totalPaise),
            ]),
            default => (string) __('This bill can be refunded ₹:left at most by :mode. Refund the rest another way, or ask someone who approves returns.', [
                'left' => Rupees::shown($draft->refundable[(string) $mode] ?? 0),
                'mode' => self::modeName((string) $mode),
            ]),
        });
    }

    /** A payment or refund mode, in the reader's language. */
    public static function modeName(string $mode): string
    {
        return match ($mode) {
            'cash' => (string) __('Cash'),
            'upi' => (string) __('UPI'),
            'card' => (string) __('Card'),
            'credit' => (string) __('the customer’s account'),
            'exchange' => (string) __('Exchange'),
            default => $mode,
        };
    }

    /**
     * The invoice's company is the counter's, and it is in the books: a
     * bill a counter's device sent waits for S7b until it is posted.
     *
     * @throws FieldErrors
     */
    private function checkInvoice(SalesInvoice $invoice, Company $company, bool $archived): void
    {
        $refusals = new Refusals;

        if ($archived) {
            $refusals->add('counter_id', (string) __('This counter, its branch or its company is archived.'));
        }

        if ($invoice->company_id !== $company->id) {
            throw FieldErrors::of('invoice_id', (string) __('This bill was issued by another company (GSTIN), so it can’t be returned here. Take the return at one of that company’s counters.'));
        }

        if (! $this->isPosted($invoice)) {
            $refusals->add('invoice_id', (string) __('This bill isn’t in the books yet, so it can’t be returned. Try again once it is posted.'));
        }

        $refusals->throwIfAny();
    }

    /** @throws FieldErrors */
    private function noteDate(string $date, SalesInvoice $invoice): string
    {
        try {
            $day = TaxRates::day(trim($date));
        } catch (InvalidArgumentException) {
            throw FieldErrors::of('document_date', (string) __('Choose a date.'));
        }

        if ($day < $invoice->document_date->toDateString()) {
            throw FieldErrors::of('document_date', (string) __('A credit note can’t be dated before its bill.'));
        }

        return $day;
    }

    /**
     * Each line asked for, once, of this invoice, with no more than is left.
     *
     * @param  array<string, int>  $returned  invoice line ID => thousandths back already
     * @return list<array{0: SalesInvoiceLine, 1: int}> the line and what comes back now, in thousandths
     *
     * @throws FieldErrors
     */
    private function askedLines(ReturnRequest $request, SalesInvoice $invoice, array $returned): array
    {
        if ($request->lines === [] || count($request->lines) > 1000) {
            throw FieldErrors::of('lines', (string) __('Choose what comes back.'));
        }

        $lines = $invoice->lines->keyBy('id');
        $refusals = new Refusals;
        $asked = [];
        $seen = [];

        foreach ($request->lines as $i => $wanted) {
            $line = $lines->get($wanted->invoiceLineId);

            if (! $line instanceof SalesInvoiceLine || isset($seen[$line->id])) {
                $refusals->add("lines.{$i}.invoice_line_id", (string) __('Choose a line of this bill, once.'));

                continue;
            }

            $seen[$line->id] = true;
            $quantity = Decimal::parse(trim($wanted->quantity), 12, 3);
            $milli = $quantity === null ? 0 : Quantity::toMilli($quantity);
            $left = Quantity::toMilli($line->quantity) - ($returned[$line->id] ?? 0);
            $problem = self::quantityProblem($milli, $left);

            if ($problem === 'enter_quantity') {
                $refusals->add("lines.{$i}.quantity", (string) __('Enter how many come back.'));
            } elseif ($problem === 'all_back') {
                $refusals->add("lines.{$i}.quantity", (string) __('All of this line has come back already.'));
            } elseif ($problem === 'more_than_left') {
                $unit = Unit::query()->find($line->unit_id);
                $refusals->add("lines.{$i}.quantity", (string) __('Only :left of this line is left to return.', [
                    'left' => $unit === null ? Quantity::fromMilli($left) : Quantity::shown($left, $unit->system_key, $unit->symbol),
                ]));
            } else {
                $asked[] = [$line, $milli];
            }
        }

        $refusals->throwIfAny();

        return $asked;
    }

    /** @param list<array{0: SalesInvoiceLine, 1: int}> $asked */
    private static function askedMilli(array $asked, string $lineId): ?int
    {
        foreach ($asked as [$line, $milli]) {
            if ($line->id === $lineId) {
                return $milli;
            }
        }

        return null;
    }

    /**
     * Each line with what comes back in the base unit and the cost it comes
     * back at: of each variant, a share of what the sale's voucher moved
     * out, by running total over every return of the bill, so all of them
     * bring back exactly what the sale moved out.
     *
     * @param  list<array{0: SalesInvoiceLine, 1: int}>  $asked
     * @param  array<string, int>  $returned
     * @param  list<ReturnLineTax>  $taxed
     * @return list<CreditNoteDraftLine>
     */
    public function withCost(SalesInvoice $invoice, array $asked, array $returned, array $taxed): array
    {
        $sale = Voucher::query()
            ->where('company_id', $invoice->company_id)
            ->where('source_type', 'sales_invoice')
            ->where('source_id', $invoice->id)
            ->where('action', 'post')
            ->value('id');
        $moved = [];

        foreach (StockMove::query()->where('voucher_id', $sale)->get(['variant_id', 'quantity', 'value_paise']) as $move) {
            $moved[$move->variant_id] = [-Quantity::toMilli($move->quantity), -$move->value_paise];
        }

        // What has come back of each variant so far, in base thousandths.
        $done = [];

        foreach ($invoice->lines as $line) {
            $done[$line->variant_id] = ($done[$line->variant_id] ?? 0) + self::base($returned[$line->id] ?? 0, $line->factor);
        }

        $lines = [];

        foreach ($asked as $i => [$line, $milli]) {
            $before = $returned[$line->id] ?? 0;
            $base = self::base($before + $milli, $line->factor) - self::base($before, $line->factor);
            $cost = 0;

            if (isset($moved[$line->variant_id]) && $base > 0) {
                [$out, $value] = $moved[$line->variant_id];
                $cost = ReturnMath::share($value, $done[$line->variant_id], $base, $out);
                $done[$line->variant_id] += $base;
            }

            $lines[] = new CreditNoteDraftLine($line, $taxed[$i] ?? throw new LogicException('Each line is worked out.'), Quantity::fromMilli($base), $cost);
        }

        return $lines;
    }

    /** Thousandths of a line's unit in its item's base unit, half up. */
    private static function base(int $milli, string $factor): int
    {
        return $milli === 0 ? 0 : Ratio::halfUp($milli, Decimal::scaled($factor, 3), 1000);
    }

    /**
     * What is left to refund in each mode the bill was paid in, after the
     * refunds of its earlier notes.
     *
     * @param  list<string>  $earlierIds
     * @return array<string, int>
     */
    public function refundable(SalesInvoice $invoice, array $earlierIds): array
    {
        $left = [];

        foreach ($invoice->payments as $payment) {
            $left[$payment->mode] = ($left[$payment->mode] ?? 0) + $payment->amount_paise;
        }

        if ($earlierIds !== []) {
            foreach (SalesCreditNoteRefund::query()->whereIn('credit_note_id', $earlierIds)->get(['mode', 'amount_paise']) as $refund) {
                $left[$refund->mode] = ($left[$refund->mode] ?? 0) - $refund->amount_paise;
            }
        }

        return array_map(fn (int $paise): int => max($paise, 0), $left);
    }
}
