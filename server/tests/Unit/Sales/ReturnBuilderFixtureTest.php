<?php

declare(strict_types=1);

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Sales\Refund;
use App\Sales\ReturnLimits;
use App\Sales\ReturnLineTax;
use App\Sales\SalesReturns;
use App\Stock\Quantity;
use App\Support\Decimal;
use App\Tax\TaxRates;
use Illuminate\Database\Eloquent\Collection;

/*
 * A credit note against a bill as the counter app works it out offline
 * (A7-1a, ADR 0047 §18), from tests/Fixtures/return-builder.json: the
 * checks SalesReturns::draft() makes, in its order, through its own pure
 * helpers (quantityProblem, gstFor, returnTax, overLimit, refundProblem),
 * on bills shaped as DeviceReturnBills gives them. No database: these run
 * without one, which is the proof that the helpers ask for nothing. The
 * counter's buildReturn (packages/ui/src/calc) runs the same cases.
 */

/** @return array{bills: array<string, array<string, mixed>>, cases: list<array<string, mixed>>} */
function rbFixture(): array
{
    /** @var array{bills: array<string, array<string, mixed>>, cases: list<array<string, mixed>>} */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/return-builder.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array{array<string, mixed>}> */
function returnBuilderCases(): array
{
    $cases = [];

    foreach (rbFixture()['cases'] as $case) {
        $cases[$case['name']] = [$case];
    }

    return $cases;
}

/**
 * The bill as unsaved models, each line's ID its line number.
 *
 * @param  array<string, mixed>  $bill
 */
function rbInvoice(array $bill): SalesInvoice
{
    $invoice = new SalesInvoice;
    $invoice->setRawAttributes(['rounding' => $bill['rounding'], 'total_paise' => $bill['total_paise']]);
    $lines = [];

    foreach ($bill['lines'] as $data) {
        $line = new SalesInvoiceLine;
        $line->setRawAttributes([
            'id' => (string) $data['line_no'],
            'line_no' => $data['line_no'],
            'quantity' => $data['sold'],
            'tax_kind' => $data['tax_kind'],
            'prices_include_tax' => $data['prices_include_tax'],
            'gross_paise' => $data['gross_paise'],
            'line_discount_paise' => $data['line_discount_paise'],
            'bill_discount_paise' => $data['bill_discount_paise'],
            'taxable_paise' => $data['taxable_paise'],
            'cgst_paise' => $data['cgst_paise'],
            'sgst_paise' => $data['sgst_paise'],
            'igst_paise' => $data['igst_paise'],
            'cess_paise' => $data['cess_paise'],
            'total_paise' => $data['total_paise'],
        ]);
        $lines[] = $line;
    }

    return $invoice->setRelation('lines', new Collection($lines));
}

/**
 * What the case comes to: the refusals, or the note's figures.
 *
 * @param  array<string, mixed>  $case
 * @return array<string, mixed>
 */
function rbBuild(array $case): array
{
    $bill = rbFixture()['bills'][$case['bill']];
    $refused = fn (string $field, string $key): array => ['refused' => [['field' => $field, 'key' => $key]]];
    $limits = new ReturnLimits($case['limits']['max_return_paise'], $case['limits']['may_exceed_mode_caps']);

    try {
        $date = TaxRates::day(trim($case['date']));
    } catch (InvalidArgumentException) {
        return $refused('document_date', 'choose_date');
    }

    if ($date < $bill['date']) {
        return $refused('document_date', 'date_before_bill');
    }

    if ($case['asked'] === [] || count($case['asked']) > 1000) {
        return $refused('lines', 'choose_lines');
    }

    $invoice = rbInvoice($bill);
    $lines = $invoice->lines->keyBy('id');
    $returned = [];

    foreach ($bill['lines'] as $data) {
        $returned[(string) $data['line_no']] = Quantity::toMilli($data['returned']);
    }

    $refusals = [];
    $asked = [];
    $seen = [];

    foreach ($case['asked'] as $i => $wanted) {
        $line = $lines->get((string) $wanted['line_no']);

        if (! $line instanceof SalesInvoiceLine || isset($seen[$line->id])) {
            $refusals[] = ['field' => "lines.{$i}.invoice_line_id", 'key' => 'choose_line_once'];

            continue;
        }

        $seen[$line->id] = true;
        $quantity = Decimal::parse(trim($wanted['quantity']), 12, 3);
        $milli = $quantity === null ? 0 : Quantity::toMilli($quantity);
        $problem = SalesReturns::quantityProblem($milli, Quantity::toMilli($line->quantity) - $returned[$line->id]);

        if ($problem === null) {
            $asked[] = [$line, $milli];
        } else {
            $refusals[] = ['field' => "lines.{$i}.quantity", 'key' => $problem];
        }
    }

    if ($refusals !== []) {
        return ['refused' => $refusals];
    }

    [$reduces, $after] = SalesReturns::gstFor($bill['document_kind'], $date, $bill['year']['ends_on'], $bill['year']['annual_return_filed_on']);
    $earlier = ['returned' => $returned, 'lines_paise' => $bill['earlier']['credited_paise'], 'total_paise' => $bill['earlier']['refunded_paise']];

    try {
        $tax = SalesReturns::returnTax($invoice, $asked, $earlier, $reduces);
    } catch (LogicException) {
        return $refused('lines', 'earlier_over_share');
    }

    if (SalesReturns::overLimit($tax->totalPaise, $limits)) {
        return $refused('lines', 'over_limit');
    }

    $problem = null;

    if (array_key_exists('refunds', $case)) {
        $refunds = array_map(fn (array $refund): Refund => new Refund($refund['mode'], $refund['amount_paise']), $case['refunds']);
        $found = SalesReturns::refundProblem($refunds, $tax->totalPaise, $bill['refundable'], $case['has_customer'], $limits);
        $problem = $found === null ? null : ['key' => $found[0], 'mode' => $found[1]];
    }

    return [
        'gst_reduced' => $reduces,
        'after_cutoff' => $after,
        'lines' => array_map(fn (ReturnLineTax $line, array $pair): array => [
            'line_no' => $pair[0]->line_no,
            'quantity' => $line->quantity,
            'tax_kind' => $line->taxKind,
            'gross' => $line->grossPaise,
            'line_discount' => $line->lineDiscountPaise,
            'bill_discount' => $line->billDiscountPaise,
            'taxable' => $line->taxablePaise,
            'cgst' => $line->cgstPaise,
            'sgst' => $line->sgstPaise,
            'igst' => $line->igstPaise,
            'cess' => $line->cessPaise,
            'total' => $line->totalPaise,
        ], $tax->lines, $asked),
        'totals' => [
            'gross' => $tax->grossPaise,
            'discount' => $tax->discountPaise,
            'taxable' => $tax->taxablePaise,
            'exempt' => $tax->exemptPaise,
            'nil_rated' => $tax->nilRatedPaise,
            'non_gst' => $tax->nonGstPaise,
            'cgst' => $tax->cgstPaise,
            'sgst' => $tax->sgstPaise,
            'igst' => $tax->igstPaise,
            'cess' => $tax->cessPaise,
            'round_off' => $tax->roundOffPaise,
            'total' => $tax->totalPaise,
        ],
        'refund_problem' => $problem,
    ];
}

it('passes every shared case', function (array $case) {
    expect(rbBuild($case))->toEqual($case['expect']);
})->with(returnBuilderCases());

it('allows "exchange" only from an exchange, never capped', function () {
    $limits = new ReturnLimits(5_000_000, false);

    expect(SalesReturns::refundProblem([new Refund('exchange', 75_900)], 75_900, ['cash' => 100], false, $limits))->toBe(['bad_refund', null])
        ->and(SalesReturns::refundProblem([new Refund('exchange', 75_900)], 75_900, ['cash' => 100], false, $limits, exchange: true))->toBeNull()
        ->and(SalesReturns::refundProblem([new Refund('exchange', 70_000), new Refund('cash', 5_900)], 75_900, ['cash' => 5_000], false, $limits, exchange: true))
        ->toBe(['over_mode_cap', 'cash']);
});
