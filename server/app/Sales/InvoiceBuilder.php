<?php

declare(strict_types=1);

namespace App\Sales;

use App\EInvoicing\EInvoicing;
use App\Models\FinancialYear;
use App\Models\GstState;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Pricing\PackPrice;
use App\Pricing\PriceListReader;
use App\Pricing\PriceResolver;
use App\Pricing\VariantPrice;
use App\Settings\Settings;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Tax\TaxRates;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Turns a bill as asked for into an InvoiceDraft, refusing whatever a save
 * would refuse (ADR 0036), with translated reasons by field:
 *
 *  - the counter, branch and company must be active, and a financial year
 *    must cover the bill's date;
 *  - the customer must be an active customer. The place of supply is a
 *    registered buyer's state; for anyone else, the state recorded on the
 *    bill (IGST Act s.10(1)(ca), ADR 0035 §15): the buyer's state typed for
 *    Rule 46(f), else the customer's (ADR 0029), else the company's own;
 *  - a bill to a registered buyer is refused while e-invoicing applies to
 *    the business (ADR 0026), until IRNs come in Phase 5;
 *  - every item, variant and pack must be for sale, every quantity fit its
 *    unit, and every item's tax rate have a version on the bill's date;
 *  - every line's prices include tax, or none do;
 *  - a GST-registered buyer's bill has no exempt, nil-rated or non-GST
 *    line beside taxable ones (ADR 0035 §10), and every line's HSN code
 *    has the digits HsnRule asks for, for any buyer above ₹5 crore of
 *    aggregate turnover (ADR 0035 §13);
 *  - a typed buyer's state is one a company may have (not legacy, not
 *    Foreign Country). Rule 46(f)'s details on a bill of ₹50,000 or more
 *    are asked for by the save only (requireBuyerDetails()): the preview
 *    carries only the buyer's state, for the place of supply;
 *  - each line's own discount plus its share of the bill's, as a part of
 *    its gross, and the bill's discounts as a whole, stay within the
 *    biller's limit. A shared discount may round up to the paisa.
 *
 * Prices come from PriceResolver with the customer's price list, rates
 * from TaxRates by the document date, the arithmetic from InvoiceMath.
 * A fixed number of queries, whatever the number of lines.
 */
final class InvoiceBuilder
{
    public const MAX_LINES = 1000;

    /** CGST Rule 46(f): ₹50,000, on the total including tax (ADR 0035 §11). */
    public const BUYER_DETAILS_FROM_PAISE = 5_000_000;

    public function __construct(
        private TaxRates $rates,
        private PriceListReader $lists,
        private Settings $settings,
        private EInvoicing $einvoicing,
    ) {}

    /**
     * @throws FieldErrors
     */
    public function build(InvoiceRequest $request): InvoiceDraft
    {
        $refusals = new Refusals;
        $counter = $request->counter->loadMissing('branch.company');
        $branch = $counter->branch;
        $company = $branch->company;

        if ($company === null) {
            throw new LogicException('A branch belongs to a company.');
        }

        if (! Str::isUuid($request->id)) {
            throw new InvalidArgumentException('An invoice is identified by a UUID.');
        }

        if ($counter->archived_at !== null || $branch->archived_at !== null || $company->archived_at !== null) {
            $refusals->add('counter_id', __('This counter, its branch or its company is archived.'));
        }

        $date = TaxRates::day($request->documentDate);
        $year = FinancialYear::query()
            ->where('company_id', $company->id)
            ->where('starts_on', '<=', $date)
            ->where('ends_on', '>=', $date)
            ->first();

        if ($year === null) {
            $refusals->add('document_date', __('No financial year of this company covers the bill\'s date.'));
        }

        $party = $request->partyId === null ? null : Party::query()->find($request->partyId);

        if ($request->partyId !== null && ($party === null || $party->archived_at !== null || ! $party->is_customer)) {
            $refusals->add('party_id', __('Choose an active customer.'));
            $party = null;
        }

        if ($party?->gstin !== null && $this->einvoicing->applies($company, $date)) {
            $refusals->add('party_id', __('E-invoicing applies to this business, so a bill to a registered buyer needs an IRN. That comes in a later release: bill them without their GSTIN, or from the back office later.'));
        }

        $stateCode = $request->buyer?->stateCode;

        if ($stateCode !== null) {
            $state = GstState::query()->find($stateCode);

            if ($state === null || $state->legacy || $state->place_of_supply_only) {
                $refusals->add('buyer.state_code', __('Choose the buyer’s state from the list.'));
            }
        }

        if ($request->lines === []) {
            $refusals->add('lines', __('Add at least one item.'));
        } elseif (count($request->lines) > self::MAX_LINES) {
            $refusals->add('lines', __('A bill has at most :count lines.', ['count' => self::MAX_LINES]));
        }

        $refusals->throwIfAny();

        $variantIds = array_values(array_unique(array_map(fn (InvoiceRequestLine $line): string => $line->variantId, $request->lines)));
        $variants = ItemVariant::query()->with('item')->whereIn('id', $variantIds)->get()->keyBy('id');
        $packIds = array_values(array_filter(array_map(fn (InvoiceRequestLine $line): ?string => $line->packId, $request->lines)));
        $packs = $packIds === [] ? collect() : ItemPack::query()->whereIn('id', $packIds)->get()->keyBy('id');
        $units = Unit::query()
            ->whereIn('id', [...$variants->map(fn (ItemVariant $variant): string => $variant->item->base_unit_id)->all(), ...$packs->pluck('unit_id')->all()])
            ->get()
            ->keyBy('id');
        $rateIds = array_values(array_unique($variants->map(fn (ItemVariant $variant): string => $variant->item->tax_rate_id)->all()));
        $versions = $this->rates->onMany($rateIds, $date);
        // Taxable, or without GST: exempt, nil-rated, non-GST (ADR 0035 §10).
        $taxKinds = $rateIds === [] ? collect() : TaxRate::query()->whereIn('id', $rateIds)->pluck('kind', 'id');
        $list = $this->lists->forGroup($party?->customer_group_id, $variantIds);
        $registered = $party?->gstin !== null;
        $turnover = $this->einvoicing->turnoverBefore($company, $date);
        $hsnDigits = HsnRule::digits($registered, $turnover);

        $lines = [];
        $inputs = [];

        foreach ($request->lines as $index => $asked) {
            $field = "lines.{$index}";
            $variant = $variants->get($asked->variantId);

            if ($variant === null || $variant->archived_at !== null || $variant->item->archived_at !== null) {
                $refusals->add("{$field}.variant_id", __('This item isn\'t for sale any more.'));

                continue;
            }

            $item = $variant->item;
            $pack = $asked->packId === null ? null : $packs->get($asked->packId);

            if ($asked->packId !== null && ($pack === null || $pack->archived_at !== null || $pack->item_id !== $item->id || $pack->purpose === 'purchase')) {
                $refusals->add("{$field}.pack_id", __('This pack isn\'t sold.'));

                continue;
            }

            // Foreign keys: every item and pack has its unit.
            $unit = $units->get($pack !== null ? $pack->unit_id : $item->base_unit_id)
                ?? throw new LogicException('An item or pack without its unit.');
            $quantity = Decimal::parse($asked->quantity, 12, $unit->decimals);

            if ($quantity === null || Decimal::isZero($quantity)) {
                $refusals->add("{$field}.quantity", $unit->decimals === 0
                    ? __('Enter a whole number above 0.')
                    : __('Enter a quantity above 0, with no more decimal places than :places.', ['places' => $unit->decimals]));

                continue;
            }

            $version = $versions[$item->tax_rate_id] ?? null;

            if ($version === null) {
                $refusals->add("{$field}.variant_id", __('This item\'s tax rate has no rate in force on the bill\'s date.'));

                continue;
            }

            if (! HsnRule::enough($item->hsn_code, $hsnDigits)) {
                $refusals->add("{$field}.variant_id", $turnover !== null && $turnover > HsnRule::TURNOVER_PAISE
                    ? __('This business’s turnover is above ₹5 crore, so every item needs an HSN code of at least :digits digits. Set it on the item.', ['digits' => $hsnDigits])
                    : __('A bill to a GST-registered buyer needs each item’s HSN code, at least :digits digits. Set it on the item.', ['digits' => $hsnDigits]));

                continue;
            }

            $price = PriceResolver::resolve(VariantPrice::of($variant), $pack === null ? null : PackPrice::of($pack), $list);
            $input = new InvoiceLineInput(
                quantity: $quantity,
                unitPricePaise: $price->pricePaise,
                pricesIncludeTax: $item->prices_include_tax,
                terms: TaxTerms::of($version),
                factor: $pack !== null ? Decimal::trim($pack->factor) : '1',
                discount: $asked->discount,
                taxKind: (string) ($taxKinds[$item->tax_rate_id] ?? throw new LogicException('An item without its tax rate.')),
            );

            if (($asked->discount?->of(InvoiceMath::gross($input)) ?? 0) > InvoiceMath::gross($input)) {
                $refusals->add("{$field}.discount", __('A discount can\'t be more than the line\'s value.'));

                continue;
            }

            $inputs[$index] = $input;
            $lines[$index] = [$item, $variant, $pack, $unit, $price, $version];
        }

        $refusals->throwIfAny();

        if (count(array_unique(array_map(fn (InvoiceLineInput $input): bool => $input->pricesIncludeTax, $inputs))) > 1) {
            $refusals->add('lines', __('Every item on a bill must have prices that include tax, or every item prices before tax. Bill these items separately.'));
        }

        // Rule 46A's invoice-cum-bill of supply is for unregistered buyers.
        if ($registered && count(array_unique(array_map(fn (InvoiceLineInput $input): bool => $input->taxKind === 'taxable', $inputs))) > 1) {
            $refusals->add('lines', __('For a GST-registered buyer, bill exempt items separately.'));
        }

        $afterLineDiscounts = array_sum(array_map(fn (InvoiceLineInput $input): int => InvoiceMath::gross($input) - ($input->discount?->of(InvoiceMath::gross($input)) ?? 0), $inputs));

        if (($request->billDiscount?->of($afterLineDiscounts) ?? 0) > $afterLineDiscounts) {
            $refusals->add('bill_discount', __('A discount can\'t be more than the bill\'s value.'));
        }

        $refusals->throwIfAny();

        if ($year === null) {
            throw new LogicException('Refused above: no financial year covers the date.');
        }

        $yearId = $year->id;
        // s.10(1)(ca): for a buyer not registered, the state recorded on the
        // invoice. A registered buyer's stays theirs; whether goods handed
        // over at the counter make it the shop's (s.10(1)(a)) is for the CA.
        $placeOfSupply = $party?->gstin !== null
            ? $party->state_code
            : ($stateCode ?? $party->state_code ?? $company->state_code);
        $interState = $placeOfSupply !== $company->state_code;
        $rounding = (string) $this->settings->get('billing.rounding', $counter);
        $tax = InvoiceMath::calculate(array_values($inputs), $interState, $request->billDiscount, $rounding);

        $this->checkDiscountLimits($tax, $request->maxDiscountBasisPoints, $refusals);
        $refusals->throwIfAny();

        $draftLines = [];

        foreach (array_values($lines) as $position => [$item, $variant, $pack, $unit, $price, $version]) {
            $input = array_values($inputs)[$position];
            $draftLines[] = new DraftLine($item, $variant, $pack, $unit, $input->quantity, $input->factor, $price, $version, $input->discount, $tax->lines[$position]);
        }

        return new InvoiceDraft(
            id: $request->id,
            company: $company,
            branch: $branch,
            counter: $counter,
            financialYearId: $yearId,
            documentDate: $date,
            party: $party,
            placeOfSupply: $placeOfSupply,
            interState: $interState,
            pricesIncludeTax: $draftLines[0]->item->prices_include_tax,
            priceListId: $list?->id,
            rounding: $rounding,
            billDiscount: $request->billDiscount,
            lines: $draftLines,
            tax: $tax,
            buyer: $request->buyer,
        );
    }

    /**
     * CGST Rule 46(f) (ADR 0035 §11 and §13): a bill of ₹50,000 or more,
     * including tax, to a buyer without a GSTIN carries the buyer's name
     * and address, the delivery address, and the state with its code. The
     * save asks, before a number is issued.
     *
     * @throws FieldErrors
     */
    public function requireBuyerDetails(InvoiceDraft $draft): void
    {
        if ($draft->party?->gstin !== null || $draft->tax->totalPaise < self::BUYER_DETAILS_FROM_PAISE) {
            return;
        }

        $refusals = new Refusals;

        if ($draft->buyerName() === null) {
            $refusals->add('buyer.name', __('A bill of ₹50,000 or more needs the buyer’s name.'));
        }

        if ($draft->buyerAddress() === null) {
            $refusals->add('buyer.address', __('A bill of ₹50,000 or more needs the buyer’s address.'));
        }

        if ($draft->buyer?->deliveryAddress === null) {
            $refusals->add('buyer.delivery_address', __('A bill of ₹50,000 or more needs the delivery address.'));
        }

        if ($draft->buyerStateCode() === null) {
            $refusals->add('buyer.state_code', __('A bill of ₹50,000 or more needs the buyer’s state.'));
        }

        $refusals->throwIfAny();
    }

    /**
     * Each line's own discount plus its share of the bill's, and the bill's
     * discounts as a whole, against the limit, as parts of gross.
     */
    private function checkDiscountLimits(InvoiceTax $tax, int $limit, Refusals $refusals): void
    {
        foreach ($tax->lines as $index => $line) {
            $discount = $line->lineDiscountPaise + $line->billDiscountPaise;

            if ($discount > self::allowed($limit, $line->grossPaise)) {
                $refusals->add("lines.{$index}.discount", __('The discounts on this line come to :percent, above your limit of :limit.', [
                    'percent' => self::percent($discount, $line->grossPaise),
                    'limit' => self::percent($limit, 10_000),
                ]));
            }
        }

        if ($tax->discountPaise > self::allowed($limit, $tax->grossPaise)) {
            $refusals->add('bill_discount', __('The bill\'s discounts come to :percent, above your limit of :limit.', [
                'percent' => self::percent($tax->discountPaise, $tax->grossPaise),
                'limit' => self::percent($limit, 10_000),
            ]));
        }
    }

    /** The most discount the limit allows on $gross: rounded up to the paisa. */
    private static function allowed(int $limitBasisPoints, int $gross): int
    {
        return intdiv($limitBasisPoints * $gross + 9_999, 10_000);
    }

    /** $part of $whole as a percentage, to two places at most: "10.01%". */
    private static function percent(int $part, int $whole): string
    {
        $basisPoints = $whole === 0 ? 0 : intdiv(2 * $part * 10_000 + $whole, 2 * $whole);
        $fraction = rtrim(sprintf('%02d', $basisPoints % 100), '0');

        return intdiv($basisPoints, 100).($fraction === '' ? '' : '.'.$fraction).'%';
    }
}
