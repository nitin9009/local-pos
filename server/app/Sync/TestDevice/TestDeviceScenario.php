<?php

declare(strict_types=1);

namespace App\Sync\TestDevice;

use App\Models\Counter;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\TaxRate;
use App\Sales\Discount;
use App\Sales\InvoiceLineInput;
use App\Sales\InvoiceMath;
use App\Sales\ShopDetails;
use App\Sales\TaxTerms;
use App\Settings\DocumentNumbering;
use App\Settings\SeriesFormat;
use App\Settings\Settings;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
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
 */
final readonly class TestDeviceScenario
{
    public function __construct(
        private TaxRates $rates,
        private DocumentNumbering $numbering,
        private Settings $settings,
        private ShopDetails $shop,
    ) {}

    /**
     * @param  array<array-key, mixed>  $scenario
     * @param  array<string, int>  $running  the last running number by prefix, moved on as bills are numbered
     * @param  array<string, array{id: string, gstin: string|null, state_code: string|null}>  $customers  by ref, with those added
     * @return list<array{kind: string, data: array<string, mixed>, hold_back: bool}>
     *
     * @throws InvalidArgumentException naming what the scenario lacks
     */
    public function entries(Counter $counter, array $scenario, array &$running, array &$customers, ?string $cashierMembershipId): array
    {
        $entries = $scenario['entries'] ?? null;

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw new InvalidArgumentException('A scenario has a list of entries.');
        }

        $built = [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                throw new InvalidArgumentException("Entry {$index} isn't an object.");
            }

            $kind = (string) ($entry['kind'] ?? '');
            $data = match ($kind) {
                'customer' => $this->customer($entry, $customers),
                'bill' => $this->bill($counter, $entry, $running, $customers, $cashierMembershipId),
                default => throw new InvalidArgumentException("Entry {$index}: unknown kind \"{$kind}\" (customer or bill)."),
            };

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
            'payments' => self::payments($entry['payments'] ?? [['mode' => 'cash']], $total),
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
     * is left.
     *
     * @return list<array{mode: string, amount_paise: int, tendered_paise: null}>
     */
    private static function payments(mixed $payments, int $total): array
    {
        if (! is_array($payments) || $payments === []) {
            throw new InvalidArgumentException('A bill’s payments are a list.');
        }

        $left = $total;
        $paid = [];

        foreach ($payments as $payment) {
            if (! is_array($payment) || ! isset($payment['mode'])) {
                throw new InvalidArgumentException('Each payment needs a mode.');
            }

            $amount = isset($payment['amount_paise']) ? (int) $payment['amount_paise'] : $left;
            $left -= $amount;
            $paid[] = ['mode' => (string) $payment['mode'], 'amount_paise' => $amount, 'tendered_paise' => null];
        }

        return $paid;
    }
}
