<?php

declare(strict_types=1);

namespace App\Sync\TestDevice;

use App\Models\Account;
use App\Models\CompanyDirector;
use App\Models\Counter;
use App\Models\DeviceBill;
use App\Models\FinancialYear;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\Party;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\SyncEntry;
use App\Models\SyncHeldEntry;
use App\Models\TaxRate;
use App\Models\User;
use App\Sales\CreditNoteCutoff;
use App\Sales\Discount;
use App\Sales\DocumentKind;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\ReturnLineTax;
use App\Sales\SalesReturns;
use App\Sales\ShopDetails;
use App\Sales\TaxTerms;
use App\Settings\DocumentNumbering;
use App\Settings\SeriesFormat;
use App\Settings\Settings;
use App\Stock\Quantity;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Turns a scenario file (resources/sync-scenarios) into the entries a
 * counter app would push (ADR 0044, entry format v1), for the staging test
 * device. Figures are worked out as the counter app does: InvoiceMath, at
 * each item's price and the rate in force on the bill's date, unless the
 * scenario says the counter printed otherwise (a stale rate, a total that
 * doesn't add up). Numbers follow the counter's own series.
 *
 * Items are found by exact name (and a variant by one of its option
 * values); customers by GSTIN; never by a partial match. Run inside the
 * test device's tenant.
 *
 * A return (S7b-2) is a credit note against a bill: one this run built
 * (by ref), one an earlier run built (by ref, kept in the device's
 * state), or one on the server by number (a web bill, or a counter's,
 * posted or not). Its figures are ReturnMath's, as the counter app works
 * them out: the bill's own tax, shares by running total over earlier
 * notes, unless the scenario says the counter knew of none (`stale`) or
 * printed GST as reduced whatever the cutoff (`print_gst_reduced`). An
 * exchange's new bill comes in the same entry, paid first by the note.
 *
 * Shifts (S7b-3a) are entries too: an open, handovers, cash to and from
 * the safe, cleared bills and the close. While a shift is open, each bill
 * and note carries its UUID, and the device's expected figures move as
 * the counter app's would: the float, plus what bills took in each mode,
 * less what notes refunded, plus change from the safe, less cash to it.
 * The close counts those figures (off by `count_off_paise`), and says it
 * expected them (off by `expected_off_paise`, a device whose sums went
 * wrong).
 */
final readonly class TestDeviceScenario
{
    public const SHIFT_KINDS = ['shift_open', 'shift_handover', 'cash_move', 'bill_cleared', 'shift_close'];

    public function __construct(
        private TaxRates $rates,
        private DocumentNumbering $numbering,
        private Settings $settings,
        private ShopDetails $shop,
        private SalesReturns $returns,
    ) {}

    /**
     * @param  array<array-key, mixed>  $scenario
     * @param  array<string, int>  $running  the last running number by prefix, moved on as bills are numbered
     * @param  array<string, array{id: string, gstin: string|null, state_code: string|null}>  $customers  by ref, with those added
     * @param  array<string, string>  $bills  bill IDs by ref, with those added
     * @param  array{id: string, cashier: string, cash: int, upi: int, card: int, credit: int, moves: array<string, array{id: string, signed: int}>}|null  $shift  the device's open shift, moved on
     * @return list<array{kind: string, data: array<string, mixed>, hold_back: bool}>
     *
     * @throws InvalidArgumentException naming what the scenario lacks
     */
    public function entries(Counter $counter, array $scenario, array &$running, array &$customers, ?string $cashierMembershipId, array &$bills = [], ?array &$shift = null): array
    {
        $entries = $scenario['entries'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new InvalidArgumentException('A scenario has a list of entries.');
        }

        $built = [];
        // The bills this run built, by ref: not on the server yet.
        $fresh = [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException("Entry {$index} isn't an object.");
            }

            $kind = (string) ($entry['kind'] ?? '');

            if (in_array($kind, self::SHIFT_KINDS, true)) {
                $built[] = ['kind' => $kind, 'data' => $this->shiftEntry($counter, $kind, $entry, $shift, $cashierMembershipId), 'hold_back' => ($entry['hold_back'] ?? false) === true];

                continue;
            }

            $data = match ($kind) {
                'customer' => $this->customer($entry, $customers),
                'bill' => $this->bill($counter, $entry, $running, $customers, $cashierMembershipId),
                'return' => $this->returnNote($counter, $entry, $running, $customers, $cashierMembershipId, $fresh, $bills),
                default => throw new InvalidArgumentException("Entry {$index}: unknown kind \"{$kind}\" (customer, bill, return, or a shift's ".implode(', ', self::SHIFT_KINDS).').'),
            };

            if ($shift !== null && $kind !== 'customer') {
                $data['shift_id'] = $shift['id'];
                $data['cashier_membership_id'] = $shift['cashier'];

                if (is_array($data['exchange'] ?? null)) {
                    $data['exchange']['shift_id'] = $shift['id'];
                    $data['exchange']['cashier_membership_id'] = $shift['cashier'];
                }

                self::tally($shift, $data);
            }

            if (isset($entry['ref']) && $kind !== 'customer') {
                $fresh[(string) $entry['ref']] = $data;
                $bills[(string) $entry['ref']] = (string) $data['id'];
            }

            $built[] = [
                'kind' => $kind === 'customer' ? 'customer' : (string) $data['_doc_type'],
                'data' => array_diff_key($data, ['_doc_type' => true]),
                'hold_back' => ($entry['hold_back'] ?? false) === true,
            ];
        }

        return $built;
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @param  array<string, array{id: string, gstin: string|null, state_code: string|null}>  $customers
     * @return array<string, mixed>
     */
    private function customer(array $entry, array &$customers): array
    {
        $ref = (string) ($entry['ref'] ?? '');
        $gstin = isset($entry['gstin']) ? (string) $entry['gstin'] : null;

        if ($ref === '' || ! isset($entry['name'])) {
            throw new InvalidArgumentException('A customer entry needs a ref and a name.');
        }

        $customers[$ref] ??= [
            'id' => (string) Str::uuid7(),
            'gstin' => $gstin,
            'state_code' => $gstin !== null ? substr($gstin, 0, 2) : (isset($entry['state_code']) ? (string) $entry['state_code'] : null),
        ];

        return array_filter([
            'id' => $customers[$ref]['id'],
            'name' => (string) $entry['name'],
            'phone' => isset($entry['phone']) ? (string) $entry['phone'] : null,
            'gstin' => $gstin,
            'state_code' => $customers[$ref]['state_code'],
            'registration_type' => $gstin !== null ? 'regular' : 'consumer',
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @param  array<string, int>  $running
     * @param  array<string, array{id: string, gstin: string|null, state_code: string|null}>  $customers
     * @return array<string, mixed>
     */
    private function bill(Counter $counter, array $entry, array &$running, array $customers, ?string $cashierMembershipId): array
    {
        $counter->loadMissing('branch.company');
        $branch = $counter->branch;
        $company = $branch->company ?? throw new LogicException('A branch belongs to a company.');
        $date = self::date((string) ($entry['date'] ?? 'today'));
        $day = $date->toDateString();

        [$customer, $partyGstin, $partyState] = $this->buyer($entry['customer'] ?? null, $customers);
        $place = $partyGstin !== null && $partyState !== null ? $partyState : $company->state_code;
        $interState = $place !== $company->state_code;

        $lines = $entry['lines'] ?? null;

        if (! is_array($lines) || $lines === []) {
            throw new InvalidArgumentException('A bill needs its lines.');
        }

        $inputs = [];
        $variants = [];

        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['item'], $line['quantity'])) {
                throw new InvalidArgumentException('Each line needs an item and a quantity.');
            }

            $item = Item::query()->where('name', (string) $line['item'])->whereNull('archived_at')->first()
                ?? throw new InvalidArgumentException("No item is named \"{$line['item']}\".");
            $variant = $this->variant($item, isset($line['variant']) ? (string) $line['variant'] : null);
            $version = $this->rates->on($item->tax_rate_id, $day)
                ?? throw new InvalidArgumentException("\"{$item->name}\" has no tax rate in force on {$day}.");
            $variants[] = $variant;
            $inputs[] = new InvoiceLineInput(
                quantity: (string) $line['quantity'],
                unitPricePaise: $variant->sale_price_paise,
                pricesIncludeTax: $item->prices_include_tax,
                // A stale rate: what the counter printed, not the server's.
                terms: isset($line['print_rate']) ? new TaxTerms((string) $line['print_rate']) : TaxTerms::of($version),
                factor: '1',
                discount: isset($line['discount_basis_points']) ? Discount::percent((int) $line['discount_basis_points']) : null,
                taxKind: (string) TaxRate::query()->whereKey($item->tax_rate_id)->value('kind'),
            );
        }

        $rounding = (string) $this->settings->get('billing.rounding', $counter);
        $tax = InvoiceMath::calculate($inputs, $interState, null, $rounding);
        // A total that doesn't add up: the counter's own arithmetic went wrong.
        $total = $tax->totalPaise + (int) ($entry['total_adjust_paise'] ?? 0);
        $docType = in_array('taxable', array_map(fn (InvoiceLineInput $input): string => $input->taxKind, $inputs), true) ? 'sales_invoice' : 'bill_of_supply';
        [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, SeriesFormat::yearOf($date));
        $running[$prefix] ??= $this->lastNumber($company->id, $docType, SeriesFormat::yearOf($date), $prefix);
        $number = ++$running[$prefix];
        $shop = $this->shop->columns($company, $branch);

        return [
            '_doc_type' => $docType,
            'v' => 1,
            'id' => (string) Str::uuid7(),
            'number' => $prefix.str_pad((string) $number, $width, '0', STR_PAD_LEFT),
            'prefix' => $prefix,
            'running_number' => $number,
            'date' => $day,
            'issued_at' => $date->setTimeFrom(CarbonImmutable::now('Asia/Kolkata'))->toIso8601String(),
            'cashier_membership_id' => $cashierMembershipId,
            'shift_id' => null,
            'customer' => $customer,
            'buyer_gstin' => $partyGstin,
            'buyer' => null,
            'place_of_supply' => $place,
            'inter_state' => $interState,
            'prices_include_tax' => $inputs[0]->pricesIncludeTax,
            'rounding' => $rounding,
            'price_list_id' => null,
            'bill_discount_basis_points' => null,
            'lines' => array_map(fn (int $index): array => [
                'variant_id' => $variants[$index]->id,
                'pack_id' => null,
                'quantity' => $inputs[$index]->quantity,
                'factor' => '1',
                'unit_price_paise' => $inputs[$index]->unitPricePaise,
                'price_source' => 'item_price',
                'tax_kind' => $tax->lines[$index]->taxKind,
                'tax_rate' => $tax->lines[$index]->rate,
                'cess_rate' => $tax->lines[$index]->cessRate,
                'discount_basis_points' => $inputs[$index]->discount?->basisPoints,
                'gross_paise' => $tax->lines[$index]->grossPaise,
                'line_discount_paise' => $tax->lines[$index]->lineDiscountPaise,
                'bill_discount_paise' => $tax->lines[$index]->billDiscountPaise,
                'taxable_paise' => $tax->lines[$index]->taxablePaise,
                'cgst_paise' => $tax->lines[$index]->cgstPaise,
                'sgst_paise' => $tax->lines[$index]->sgstPaise,
                'igst_paise' => $tax->lines[$index]->igstPaise,
                'cess_paise' => $tax->lines[$index]->cessPaise,
                'total_paise' => $tax->lines[$index]->totalPaise,
            ], array_keys($inputs)),
            'round_off_paise' => $tax->roundOffPaise,
            'total_paise' => $total,
            'payments' => self::payments($entry['payments'] ?? [['mode' => 'cash']], $total, (int) ($entry['_exchange_paise'] ?? 0)),
            'copy' => $docType === 'bill_of_supply' ? null : 'original',
            'shop' => [
                'name' => $shop['shop_name'],
                'legal_name' => $shop['shop_legal_name'],
                'address' => $shop['shop_address'],
                'signatory' => $shop['signatory_name'],
            ],
        ];
    }

    /**
     * The bill's customer: one this scenario's device added (by ref), or a
     * customer on the server (by GSTIN).
     *
     * @param  array<string, array{id: string, gstin: string|null, state_code: string|null}>  $customers
     * @return array{0: array{counter_id?: string, party_id?: string}|null, 1: string|null, 2: string|null}
     */
    private function buyer(mixed $customer, array $customers): array
    {
        if ($customer === null) {
            return [null, null, null];
        }

        if (is_array($customer) && isset($customer['ref'])) {
            $known = $customers[(string) $customer['ref']] ?? throw new InvalidArgumentException("No customer has the ref \"{$customer['ref']}\"; add a customer entry first.");

            return [['counter_id' => $known['id']], $known['gstin'], $known['state_code']];
        }

        if (is_array($customer) && isset($customer['gstin'])) {
            $party = Party::query()->where('gstin', strtoupper((string) $customer['gstin']))->whereNull('archived_at')->first()
                ?? throw new InvalidArgumentException("No customer has the GSTIN {$customer['gstin']}.");

            return [['party_id' => $party->id], $party->gstin, $party->state_code];
        }

        throw new InvalidArgumentException('A bill’s customer is {"ref": …} or {"gstin": …}.');
    }

    private function variant(Item $item, ?string $option): ItemVariant
    {
        $variants = ItemVariant::query()->where('item_id', $item->id)->whereNull('archived_at')->get();
        $found = $option === null
            ? $variants->firstWhere('is_default', true)
            : $variants->first(fn (ItemVariant $variant): bool => in_array($option, array_values($variant->options), true));

        return $found ?? throw new InvalidArgumentException("\"{$item->name}\" has no variant \"{$option}\".");
    }

    private function lastNumber(string $companyId, string $docType, int $year, string $prefix): int
    {
        $last = DB::table('document_series')
            ->where('company_id', $companyId)
            ->where('doc_type', $docType)
            ->where('financial_year', $year)
            ->where('prefix', $prefix)
            ->value('last_number');

        return is_numeric($last) ? (int) $last : 0;
    }

    /**
     * "today", "today-3" (three days ago) or a date, in India.
     */
    private static function date(string $value): CarbonImmutable
    {
        $today = CarbonImmutable::today('Asia/Kolkata');

        if ($value === 'today') {
            return $today;
        }

        if (preg_match('/^today-(\d{1,3})$/', $value, $match) === 1) {
            return $today->subDays((int) $match[1]);
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Asia/Kolkata')
            ?: throw new InvalidArgumentException("\"{$value}\" isn't a date: use today, today-N or YYYY-MM-DD.");
    }

    /**
     * Payments as the scenario lists them; one without an amount pays what
     * is left, and none is added for nothing. An exchange's new bill is
     * paid first by its credit note ($exchangePaise).
     *
     * @return list<array{mode: string, amount_paise: int, tendered_paise: null}>
     */
    private static function payments(mixed $payments, int $total, int $exchangePaise = 0): array
    {
        if (! is_array($payments) || $payments === []) {
            throw new InvalidArgumentException('A bill’s payments are a list.');
        }

        $paid = $exchangePaise > 0 ? [['mode' => 'exchange', 'amount_paise' => $exchangePaise, 'tendered_paise' => null]] : [];
        $left = $total - $exchangePaise;

        foreach ($payments as $payment) {
            if (! is_array($payment) || ! isset($payment['mode'])) {
                throw new InvalidArgumentException('Each payment needs a mode.');
            }

            $amount = isset($payment['amount_paise']) ? (int) $payment['amount_paise'] : $left;

            if ($amount <= 0) {
                continue;
            }

            $left -= $amount;
            $paid[] = ['mode' => (string) $payment['mode'], 'amount_paise' => $amount, 'tendered_paise' => null];
        }

        return $paid;
    }

    /**
     * A credit note against a bill, as the counter app prints it (credit
     * note format v1), with an exchange's new bill if the scenario has one.
     *
     * @param  array<array-key, mixed>  $entry
     * @param  array<string, int>  $running
     * @param  array<string, array{id: string, gstin: string|null, state_code: string|null}>  $customers
     * @param  array<string, array<string, mixed>>  $fresh  bills this run built, by ref
     * @param  array<string, string>  $bills  bill IDs by ref, from earlier runs
     * @return array<string, mixed>
     */
    private function returnNote(Counter $counter, array $entry, array &$running, array $customers, ?string $cashierMembershipId, array $fresh, array $bills): array
    {
        $counter->loadMissing('branch.company');
        $branch = $counter->branch;
        $company = $branch->company ?? throw new LogicException('A branch belongs to a company.');
        $date = self::date((string) ($entry['date'] ?? 'today'));
        $day = $date->toDateString();
        $invoice = $this->sold($entry['bill'] ?? null, $company->id, $fresh, $bills);

        $lines = $entry['lines'] ?? null;

        if (! is_array($lines) || $lines === []) {
            throw new InvalidArgumentException('A return needs its lines.');
        }

        $asked = [];

        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['quantity']) || (! isset($line['line']) && ! isset($line['item']))) {
                throw new InvalidArgumentException('Each returned line needs the bill’s line (line, or item and variant) and a quantity.');
            }

            $asked[] = [$this->soldLine($invoice, $line), Quantity::toMilli((string) $line['quantity'])];
        }

        // A counter that knew of no earlier return: what is left is the whole bill.
        $earlier = ($entry['stale'] ?? false) === true
            ? ['ids' => [], 'returned' => [], 'lines_paise' => 0, 'total_paise' => 0]
            : $this->returns->earlier($invoice);
        $reduces = $this->reducesGst($invoice, $company->id, $day);
        $printedReduced = isset($entry['print_gst_reduced']) ? $entry['print_gst_reduced'] === true : $reduces;
        $tax = SalesReturns::returnTax($invoice, $asked, $earlier, $printedReduced);
        [$prefix, $width] = $this->numbering->prefixFor($counter, 'credit_note', SeriesFormat::yearOf($date));
        $running[$prefix] ??= $this->lastNumber($company->id, 'credit_note', SeriesFormat::yearOf($date), $prefix);
        $number = ++$running[$prefix];
        $id = (string) Str::uuid7();
        $exchange = null;
        $set = 0;

        if (is_array($entry['exchange'] ?? null)) {
            $new = $entry['exchange'];
            // The new bill's total decides what the note settles; work it out first.
            $probe = $running;
            $draft = $this->bill($counter, ['lines' => $new['lines'] ?? null, 'customer' => $new['customer'] ?? null, 'date' => $day, 'payments' => [['mode' => 'cash']]], $probe, $customers, $cashierMembershipId);
            $set = min($tax->totalPaise, (int) $draft['total_paise']);
            $exchange = $this->bill($counter, ['lines' => $new['lines'] ?? null, 'customer' => $new['customer'] ?? null, 'date' => $day, 'payments' => $new['payments'] ?? [['mode' => 'cash']], '_exchange_paise' => $set], $running, $customers, $cashierMembershipId);
            $exchange['doc_type'] = $exchange['_doc_type'];
            unset($exchange['_doc_type']);
        }

        $refunds = array_map(fn (array $refund): array => ['mode' => $refund['mode'], 'amount_paise' => $refund['amount_paise']], self::payments($entry['refunds'] ?? [['mode' => 'cash']], $tax->totalPaise, $set));
        $shop = $this->shop->columns($company, $branch);

        return array_filter([
            '_doc_type' => 'credit_note',
            'v' => 1,
            'id' => $id,
            'number' => $prefix.str_pad((string) $number, $width, '0', STR_PAD_LEFT),
            'prefix' => $prefix,
            'running_number' => $number,
            'date' => $day,
            'invoice_id' => $invoice->id,
            'issued_at' => $date->setTimeFrom(CarbonImmutable::now('Asia/Kolkata'))->toIso8601String(),
            'cashier_membership_id' => $cashierMembershipId,
            'shift_id' => null,
            'gst_reduced' => $printedReduced,
            'lines' => array_map(fn (ReturnLineTax $line, int $index): array => [
                'invoice_line_no' => $asked[$index][0]->line_no,
                'quantity' => $line->quantity,
                'gross_paise' => $line->grossPaise,
                'line_discount_paise' => $line->lineDiscountPaise,
                'bill_discount_paise' => $line->billDiscountPaise,
                'taxable_paise' => $line->taxablePaise,
                'cgst_paise' => $line->cgstPaise,
                'sgst_paise' => $line->sgstPaise,
                'igst_paise' => $line->igstPaise,
                'cess_paise' => $line->cessPaise,
                'total_paise' => $line->totalPaise,
            ], $tax->lines, array_keys($tax->lines)),
            'round_off_paise' => $tax->roundOffPaise,
            'total_paise' => $tax->totalPaise,
            'refunds' => $refunds,
            'shop' => [
                'name' => $shop['shop_name'],
                'legal_name' => $shop['shop_legal_name'],
                'address' => $shop['shop_address'],
                'signatory' => $shop['signatory_name'],
            ],
            'exchange' => $exchange,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The bill a return is against, with its lines: on the server (an
     * invoice, or a counter's bill not posted, read from what it sent),
     * or built earlier in this run.
     *
     * @param  array<string, array<string, mixed>>  $fresh
     * @param  array<string, string>  $bills
     */
    private function sold(mixed $bill, string $companyId, array $fresh, array $bills): SalesInvoice
    {
        if (is_array($bill) && isset($bill['ref'])) {
            $ref = (string) $bill['ref'];

            if (isset($fresh[$ref])) {
                return self::unposted($fresh[$ref], $companyId);
            }

            $id = $bills[$ref] ?? throw new InvalidArgumentException("No bill has the ref \"{$ref}\".");
            $invoice = SalesInvoice::query()->with('lines')->find($id);

            return $invoice ?? self::unposted($this->sent(DeviceBill::query()->findOrFail($id)), $companyId);
        }

        if (is_array($bill) && isset($bill['number'])) {
            $number = (string) $bill['number'];
            $invoice = SalesInvoice::query()->with('lines')->where('company_id', $companyId)->where('number', $number)->first();

            if ($invoice !== null) {
                return $invoice;
            }

            $sent = DeviceBill::query()->where('company_id', $companyId)->where('number', $number)->where('doc_type', '!=', 'credit_note')->first()
                ?? throw new InvalidArgumentException("No bill has the number {$number}.");

            return self::unposted($this->sent($sent), $companyId);
        }

        throw new InvalidArgumentException('A return’s bill is {"ref": …} or {"number": …}.');
    }

    /**
     * What a counter sent for a bill the server holds but hasn't posted.
     *
     * @return array<string, mixed>
     */
    private function sent(DeviceBill $bill): array
    {
        $payload = $bill->sync_entry_id !== null
            ? SyncEntry::query()->whereKey($bill->sync_entry_id)->value('payload')
            : SyncHeldEntry::query()->whereKey($bill->held_entry_id)->value('payload');
        $entry = is_string($payload) ? json_decode($payload, true, 32) : null;

        if (! is_array($entry) || ! is_array($entry['data'] ?? null)) {
            throw new InvalidArgumentException("What the counter sent for {$bill->number} can't be read.");
        }

        return array_combine(array_map('strval', array_keys($entry['data'])), array_values($entry['data']));
    }

    /**
     * A bill as a counter printed it, shaped as an invoice for ReturnMath:
     * never saved.
     *
     * @param  array<string, mixed>  $data
     */
    private static function unposted(array $data, string $companyId): SalesInvoice
    {
        $id = (string) ($data['id'] ?? '');
        $printed = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
        $lines = [];

        foreach ($printed as $index => $line) {
            if (! is_array($line)) {
                continue;
            }

            $lines[] = (new SalesInvoiceLine)->forceFill([
                'id' => "{$id}:".($index + 1),
                'line_no' => $index + 1,
                'variant_id' => (string) ($line['variant_id'] ?? ''),
                'quantity' => (string) ($line['quantity'] ?? '0'),
                'factor' => (string) ($line['factor'] ?? '1'),
                'tax_kind' => (string) ($line['tax_kind'] ?? 'taxable'),
                'prices_include_tax' => ($data['prices_include_tax'] ?? false) === true,
                'gross_paise' => (int) ($line['gross_paise'] ?? 0),
                'line_discount_paise' => (int) ($line['line_discount_paise'] ?? 0),
                'bill_discount_paise' => (int) ($line['bill_discount_paise'] ?? 0),
                'taxable_paise' => (int) ($line['taxable_paise'] ?? 0),
                'cgst_paise' => (int) ($line['cgst_paise'] ?? 0),
                'sgst_paise' => (int) ($line['sgst_paise'] ?? 0),
                'igst_paise' => (int) ($line['igst_paise'] ?? 0),
                'cess_paise' => (int) ($line['cess_paise'] ?? 0),
                'total_paise' => (int) ($line['total_paise'] ?? 0),
            ]);
        }

        $invoice = (new SalesInvoice)->forceFill([
            'id' => $id,
            'company_id' => $companyId,
            'document_date' => (string) ($data['date'] ?? ''),
            'rounding' => (string) ($data['rounding'] ?? '1.00'),
            'total_paise' => (int) ($data['total_paise'] ?? 0),
        ]);
        $invoice->setRelation('lines', new Collection($lines));

        return $invoice;
    }

    /**
     * The bill's line a returned line names: by its number, or by item
     * (and variant).
     *
     * @param  array<array-key, mixed>  $line
     */
    private function soldLine(SalesInvoice $invoice, array $line): SalesInvoiceLine
    {
        if (isset($line['line'])) {
            return $invoice->lines->firstWhere('line_no', (int) $line['line'])
                ?? throw new InvalidArgumentException("The bill has no line {$line['line']}.");
        }

        $item = Item::query()->where('name', (string) $line['item'])->whereNull('archived_at')->first()
            ?? throw new InvalidArgumentException("No item is named \"{$line['item']}\".");
        $variant = $this->variant($item, isset($line['variant']) ? (string) $line['variant'] : null);

        return $invoice->lines->firstWhere('variant_id', $variant->id)
            ?? throw new InvalidArgumentException("The bill has no line of \"{$item->name}\".");
    }

    /**
     * Whether a note dated $day reduces GST on the bill (ADR 0041 §4), as
     * the server decides it: never on a bill of supply, and only up to the
     * s.34(2) cutoff of the bill's year.
     */
    private function reducesGst(SalesInvoice $invoice, string $companyId, string $day): bool
    {
        $kinds = array_values(array_map(fn (SalesInvoiceLine $line): string => $line->tax_kind, $invoice->lines->all()));

        if ($kinds === [] || DocumentKind::of($kinds) === DocumentKind::BILL_OF_SUPPLY) {
            return false;
        }

        $sold = $invoice->document_date->toDateString();
        $year = FinancialYear::query()->where('company_id', $companyId)->where('starts_on', '<=', $sold)->where('ends_on', '>=', $sold)->first();

        return $year !== null && CreditNoteCutoff::reducesGst($day, $year->ends_on->toDateString(), $year->annual_return_filed_on?->toDateString());
    }

    /**
     * A shift entry as the counter app sends it (format v1).
     *
     * @param  array<array-key, mixed>  $entry
     * @param  array{id: string, cashier: string, cash: int, upi: int, card: int, credit: int, moves: array<string, array{id: string, signed: int}>}|null  $shift
     * @return array<string, mixed>
     */
    private function shiftEntry(Counter $counter, string $kind, array $entry, ?array &$shift, ?string $cashierMembershipId): array
    {
        $cashier = $cashierMembershipId ?? throw new InvalidArgumentException('Shift entries name the cashier: give --cashier.');
        $now = CarbonImmutable::now('Asia/Kolkata');

        if ($kind === 'shift_open') {
            if ($shift !== null) {
                throw new InvalidArgumentException('The test device has a shift open already: close it first.');
            }

            $float = (int) ($entry['float_paise'] ?? 0);
            $shift = ['id' => (string) Str::uuid7(), 'cashier' => $cashier, 'cash' => $float, 'upi' => 0, 'card' => 0, 'credit' => 0, 'moves' => []];

            return [
                'v' => 1,
                'shift_id' => $shift['id'],
                'cashier_membership_id' => $cashier,
                'opened_at' => $now->toIso8601String(),
                'business_date' => self::date((string) ($entry['date'] ?? 'today'))->toDateString(),
                'float_paise' => $float,
            ];
        }

        if ($shift === null) {
            throw new InvalidArgumentException("A {$kind} needs an open shift: open one first.");
        }

        if ($kind === 'shift_handover') {
            $to = self::membership((string) ($entry['to'] ?? ''));
            $counted = isset($entry['count_off_paise']) ? $shift['cash'] + (int) $entry['count_off_paise'] : null;
            $data = [
                'v' => 1,
                'shift_id' => $shift['id'],
                'from_membership_id' => $shift['cashier'],
                'to_membership_id' => $to,
                'handed_at' => $now->toIso8601String(),
                'counted_cash_paise' => $counted,
                'expected_cash_paise' => $counted === null ? null : $shift['cash'],
            ];
            $shift['cashier'] = $to;

            return $data;
        }

        if ($kind === 'cash_move') {
            $reason = (string) ($entry['reason'] ?? '');
            $id = (string) Str::uuid7();
            $amount = (int) ($entry['amount_paise'] ?? 0);
            $correctsId = null;

            if ($reason === 'correction') {
                $ref = (string) ($entry['corrects'] ?? '');
                $corrected = $shift['moves'][$ref] ?? throw new InvalidArgumentException("No cash move has the ref \"{$ref}\".");
                $correctsId = $corrected['id'];
                $amount = abs($corrected['signed']);
                $shift['cash'] -= $corrected['signed'];
            } else {
                $signed = match ($reason) {
                    'safe_drop', 'owner_drawings', 'petty_expense' => -$amount,
                    default => $amount,
                };
                $shift['cash'] += $signed;

                if (isset($entry['ref'])) {
                    $shift['moves'][(string) $entry['ref']] = ['id' => $id, 'signed' => $signed];
                }
            }

            return array_filter([
                'v' => 1,
                'shift_id' => $shift['id'],
                'move_id' => $id,
                'reason' => $reason,
                'amount_paise' => $amount,
                // A petty expense names its account (S7b-3b): by ID, or here by its name.
                'account_id' => $reason === 'petty_expense' ? $this->expenseAccount($counter, $entry) : null,
                // A company's owner's cash names its director (ADR 0044 D3): by ID, or here by name; left out, it is held.
                'director_id' => in_array($reason, ['owner_drawings', 'owner_capital'], true) ? $this->director($counter, $entry) : null,
                'note' => isset($entry['note']) ? (string) $entry['note'] : null,
                'corrects_id' => $correctsId,
                'membership_id' => $shift['cashier'],
                'moved_at' => $now->toIso8601String(),
            ], fn (mixed $value): bool => $value !== null);
        }

        if ($kind === 'bill_cleared') {
            return [
                'v' => 1,
                'shift_id' => $shift['id'],
                'clear_id' => (string) Str::uuid7(),
                'line_count' => (int) ($entry['line_count'] ?? 1),
                'total_paise' => (int) ($entry['total_paise'] ?? 0),
                'membership_id' => $shift['cashier'],
                'cleared_at' => $now->toIso8601String(),
            ];
        }

        // The close: counted as expected, off by count_off_paise; the
        // device's own expected cash off by expected_off_paise.
        $expectedCash = $shift['cash'] + (int) ($entry['expected_off_paise'] ?? 0);
        $data = [
            'v' => 1,
            'shift_id' => $shift['id'],
            'count_id' => (string) Str::uuid7(),
            'membership_id' => $shift['cashier'],
            'closed_at' => $now->toIso8601String(),
            'closed_on' => self::date((string) ($entry['date'] ?? 'today'))->toDateString(),
            'blind' => ($entry['blind'] ?? true) === true,
            'cash_paise' => max(0, $shift['cash'] + (int) ($entry['count_off_paise'] ?? 0)),
            'denominations' => null,
            'upi_paise' => $shift['upi'],
            'card_paise' => $shift['card'],
            'expected_cash_paise' => $expectedCash,
            'expected_upi_paise' => $shift['upi'],
            'expected_card_paise' => $shift['card'],
            'credit_paise' => $shift['credit'],
        ];
        $shift = null;

        return $data;
    }

    /**
     * A director's cash names its director: director_id as given (any
     * UUID, to test one the server doesn't know), else the company's
     * director in use named `director`; neither, and none is sent.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private function director(Counter $counter, array $entry): ?string
    {
        if (isset($entry['director_id'])) {
            return (string) $entry['director_id'];
        }

        $name = mb_strtolower(trim((string) ($entry['director'] ?? '')));

        if ($name === '') {
            return null;
        }

        $counter->loadMissing('branch');
        $director = CompanyDirector::query()->where('company_id', $counter->branch->company_id)->whereNull('archived_at')->get()
            ->first(fn (CompanyDirector $each): bool => mb_strtolower($each->name) === $name);

        return $director->id ?? throw new InvalidArgumentException("No director in use is named \"{$name}\" in this company.");
    }

    /**
     * A petty expense's account: account_id as given (any UUID, to test
     * one the server doesn't know), else the company's account named
     * `account`, as it is shown or stored.
     *
     * @param  array<array-key, mixed>  $entry
     */
    private function expenseAccount(Counter $counter, array $entry): string
    {
        if (isset($entry['account_id'])) {
            return (string) $entry['account_id'];
        }

        $name = mb_strtolower(trim((string) ($entry['account'] ?? '')));

        if ($name === '') {
            throw new InvalidArgumentException('A petty expense names its account: give "account" (its name) or "account_id".');
        }

        $counter->loadMissing('branch');
        $companyId = $counter->branch->company_id;
        $account = Account::query()->where('company_id', $companyId)->get()
            ->first(fn (Account $account): bool => mb_strtolower($account->name) === $name || mb_strtolower($account->shownName()) === $name);

        return $account->id ?? throw new InvalidArgumentException("The test device's company has no account named \"{$entry['account']}\".");
    }

    /**
     * Moves the shift's expected figures by a bill's payments, a note's
     * refunds and an exchange's new bill, as the counter app does.
     *
     * @param  array{id: string, cashier: string, cash: int, upi: int, card: int, credit: int, moves: array<string, array{id: string, signed: int}>}  $shift
     * @param  array<string, mixed>  $data
     */
    private static function tally(array &$shift, array $data): void
    {
        $flows = [];

        foreach (is_array($data['payments'] ?? null) ? $data['payments'] : [] as $payment) {
            $flows[] = [(string) $payment['mode'], (int) $payment['amount_paise']];
        }

        foreach (is_array($data['refunds'] ?? null) ? $data['refunds'] : [] as $refund) {
            $flows[] = [(string) $refund['mode'], -(int) $refund['amount_paise']];
        }

        $exchange = is_array($data['exchange'] ?? null) ? $data['exchange'] : [];

        foreach (is_array($exchange['payments'] ?? null) ? $exchange['payments'] : [] as $payment) {
            $flows[] = [(string) $payment['mode'], (int) $payment['amount_paise']];
        }

        foreach ($flows as [$mode, $paise]) {
            match ($mode) {
                'cash' => $shift['cash'] += $paise,
                'upi' => $shift['upi'] += $paise,
                'card' => $shift['card'] += $paise,
                'credit' => $shift['credit'] += $paise,
                default => null,
            };
        }
    }

    /** A cashier's membership of the business, by the user's email. */
    private static function membership(string $email): string
    {
        $user = User::query()->where('email', strtolower($email))->value('id')
            ?? throw new InvalidArgumentException('A handover names the next cashier by email, a user of this business.');
        $membership = Membership::query()->where('user_id', $user)->value('id');

        return is_string($membership) ? $membership : throw new InvalidArgumentException('That user isn’t a member of the test device’s business.');
    }
}
