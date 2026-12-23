<?php

declare(strict_types=1);

use App\Business\CompanyService;
use App\Devices\CounterService;
use App\EInvoicing\EInvoicing;
use App\Items\ItemService;
use App\Models\Counter;
use App\Models\CustomerGroup;
use App\Models\FinancialYear;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\SalesInvoiceLine;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Parties\CustomerGroupService;
use App\Parties\PartyService;
use App\Pricing\PriceListService;
use App\Pricing\PriceSource;
use App\Sales\Buyer;
use App\Sales\Discount;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceDraft;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Settings\Gstin;
use App\Settings\Settings;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Tax\HsnImport;
use App\Tax\TaxRates;
use App\Tax\TaxRateService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Building a sales invoice (ADR 0036): prices, rates by the document date,
 * the place of supply, and every refusal a save makes; then saving it, with
 * each line keeping what it was taxed at. Expected figures are worked out
 * from the rules: CGST and SGST each net × half the rate ÷ (100% + rate)
 * for a price that includes tax, half up.
 */

const INVOICE_HSN_CODES = ['3401', '340111', '34011190', '1006', '7318'];

beforeEach(function () {
    // The HSN library is a platform table only the owner role writes; these
    // codes are committed for the test and removed afterwards (as ItemHsnTest).
    $library = DB::connection(HsnImport::CONNECTION)->table('hsn_codes');
    $library->insertOrIgnore([
        ['code' => '3401', 'kind' => 'hsn', 'description' => 'SOAP', 'chapter' => '34', 'heading' => '3401', 'subheading' => null],
        ['code' => '340111', 'kind' => 'hsn', 'description' => 'SOAP FOR TOILET USE', 'chapter' => '34', 'heading' => '3401', 'subheading' => '340111'],
        ['code' => '34011190', 'kind' => 'hsn', 'description' => 'OTHER TOILET SOAP', 'chapter' => '34', 'heading' => '3401', 'subheading' => '340111'],
        ['code' => '1006', 'kind' => 'hsn', 'description' => 'RICE', 'chapter' => '10', 'heading' => '1006', 'subheading' => null],
        ['code' => '7318', 'kind' => 'hsn', 'description' => 'SCREWS, BOLTS, NUTS', 'chapter' => '73', 'heading' => '7318', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Billing shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'gstin' => ibGstin('27AAACA1234A1Z'), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');
        $counter = app(CounterService::class)->create($this->owner, $branch, 'Counter 1', 'C1');
        $soap = ibItem($this->owner, 'Neem soap', 'pcs', 'gst_18', 10_000, true, '3401');
        $rice = ibItem($this->owner, 'Basmati rice', 'kg', 'gst_5', 8_000, true, '1006');
        $bolt = ibItem($this->owner, 'Steel bolt', 'pcs', 'gst_18', 5_000, false, '7318');
        $bag = app(ItemService::class)->addPack($this->owner, $rice, Unit::query()->where('system_key', 'bag')->sole(), '30', 'both', 230_000);

        return compact('company', 'branch', 'counter', 'soap', 'rice', 'bolt', 'bag');
    });

    foreach ($set as $key => $value) {
        $this->{$key} = $value;
    }
});

afterEach(function () {
    $runtime = DB::connection();

    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', INVOICE_HSN_CODES)->delete();
});

function ibGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function ibItem(User $admin, string $name, string $unit, string $rate, int $sale, bool $includesTax, ?string $hsn): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => $hsn,
        'tax_rate_id' => TaxRate::query()->where('system_key', $rate)->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => $includesTax,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => null]);
}

function ibVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

/**
 * @param  list<InvoiceRequestLine>  $lines
 */
function ibBuild(Counter $counter, array $lines, int $limit = 10_000, ?Party $party = null, ?Discount $bill = null, string $date = '2026-12-10'): InvoiceDraft
{
    return app(InvoiceBuilder::class)->build(new InvoiceRequest((string) Str::uuid7(), $counter, $date, $lines, $limit, $party?->id, $bill));
}

/** @return array<string, string> the refusals, by field */
function ibRefusals(Closure $build): array
{
    try {
        $build();
    } catch (FieldErrors $e) {
        return $e->errors;
    }

    test()->fail('Expected the bill to be refused.');
}

function ibCustomer(User $owner, string $name, ?string $gstin = null, ?CustomerGroup $group = null): Party
{
    return app(PartyService::class)->create($owner, [
        'name' => $name,
        'is_customer' => true,
        'is_supplier' => false,
        'registration_type' => $gstin === null ? 'consumer' : 'regular',
        'gstin' => $gstin,
        'customer_group_id' => $group?->id,
    ]);
}

it('builds a cash bill: prices from the items, tax by line within the state, the year and the rounding', function () {
    $this->context->run($this->tenant, function () {
        $draft = ibBuild($this->counter, [
            new InvoiceRequestLine(ibVariant($this->soap), '2'),
            new InvoiceRequestLine(ibVariant($this->rice), '1.5'),
        ]);

        // Soap: ₹200 with 18%: 20000 × 9% ÷ 118% = 1525.42 → 1525 each.
        // Rice: 1.5 kg × ₹80 = ₹120 with 5%: 12000 × 2.5% ÷ 105% = 285.71 → 286 each.
        expect($draft->placeOfSupply)->toBe('27')
            ->and($draft->interState)->toBeFalse()
            ->and($draft->pricesIncludeTax)->toBeTrue()
            ->and($draft->rounding)->toBe('1.00')
            ->and($draft->financialYearId)->toBe(FinancialYear::query()->where('company_id', $this->company->id)->sole()->id)
            ->and($draft->lines[0]->price->source)->toBe(PriceSource::Item)
            ->and([$draft->lines[0]->tax->taxablePaise, $draft->lines[0]->tax->cgstPaise, $draft->lines[0]->tax->sgstPaise])->toBe([16_950, 1_525, 1_525])
            ->and([$draft->lines[1]->tax->taxablePaise, $draft->lines[1]->tax->cgstPaise, $draft->lines[1]->tax->rate])->toBe([11_428, 286, '5'])
            ->and($draft->tax->totalPaise)->toBe(32_000)
            ->and($draft->tax->roundOffPaise)->toBe(0);
    });
});

it('sells by the pack at its own price, and reads a fixed number of queries whatever the lines', function () {
    $this->context->run($this->tenant, function () {
        $draft = ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->rice), '2', $this->bag->id)]);

        expect($draft->lines[0]->factor)->toBe('30')
            ->and($draft->lines[0]->unit->uqc_code)->toBe('BAG')
            ->and($draft->lines[0]->price->source)->toBe(PriceSource::Pack)
            ->and($draft->tax->grossPaise)->toBe(460_000);

        $count = function (array $lines): int {
            app(Settings::class)->forget();
            DB::flushQueryLog();
            DB::enableQueryLog();
            ibBuild($this->counter, $lines);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        // Both bills sell a pack: packs are read once per bill, and only when a line has one.
        $few = $count([new InvoiceRequestLine(ibVariant($this->rice), '1', $this->bag->id)]);
        $many = $count([
            new InvoiceRequestLine(ibVariant($this->soap), '1'),
            new InvoiceRequestLine(ibVariant($this->rice), '1'),
            new InvoiceRequestLine(ibVariant($this->rice), '2', $this->bag->id),
            new InvoiceRequestLine(ibVariant($this->soap), '3'),
        ]);

        expect($many)->toBe($few);
    });
});

it('takes the place of supply and the price list from the customer: IGST for a buyer in another state', function () {
    $this->context->run($this->tenant, function () {
        $group = app(CustomerGroupService::class)->create($this->owner, 'Traders');
        $list = app(PriceListService::class)->create($this->owner, 'Trade', '10', false);
        app(PriceListService::class)->addGroup($this->owner, $list, $group);
        $buyer = ibCustomer($this->owner, 'Bengaluru Traders', ibGstin('29AAACB1234A1Z'), $group);

        $draft = ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->soap), '1')], party: $buyer);

        // ₹100 less 10% = ₹90 with 18% IGST: 9000 × 18% ÷ 118% = 1372.88 → 1373.
        expect($draft->placeOfSupply)->toBe('29')
            ->and($draft->interState)->toBeTrue()
            ->and($draft->priceListId)->toBe($list->id)
            ->and($draft->lines[0]->price->source)->toBe(PriceSource::ListPercentage)
            ->and([$draft->lines[0]->tax->grossPaise, $draft->lines[0]->tax->igstPaise, $draft->lines[0]->tax->cgstPaise, $draft->lines[0]->tax->taxablePaise])->toBe([9_000, 1_373, 0, 7_627]);
    });
});

it('refuses what a save would refuse, by field', function () {
    $this->context->run($this->tenant, function () {
        $soap = ibVariant($this->soap);
        $supplier = app(PartyService::class)->create($this->owner, ['name' => 'Only a supplier', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered']);
        $future = app(TaxRateService::class)->create($this->owner, 'GST from next week', 'taxable', '18', '2026-12-20');
        $later = app(ItemService::class)->create($this->owner, [
            'name' => 'Not yet taxed', 'kind' => 'goods', 'category_id' => null, 'brand_id' => null, 'hsn_code' => null,
            'tax_rate_id' => $future->id, 'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id, 'prices_include_tax' => true,
        ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 1_000, 'cost_paise' => null]);
        $otherPack = ItemPack::query()->whereKey($this->bag->id)->sole();

        expect(ibRefusals(fn () => ibBuild($this->counter, [])))->toHaveKey('lines')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine($soap, '1')], party: $supplier)))->toHaveKey('party_id')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine((string) Str::uuid7(), '1')])))->toHaveKey('lines.0.variant_id')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine($soap, '1', $otherPack->id)])))->toHaveKey('lines.0.pack_id')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine($soap, '1.5')])))->toBe(['lines.0.quantity' => 'Enter a whole number above 0.'])
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->rice), '0.0005')])))->toHaveKey('lines.0.quantity')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($later), '1')])))->toBe(['lines.0.variant_id' => 'This item\'s tax rate has no rate in force on the bill\'s date.'])
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine($soap, '1', discount: Discount::amount(10_001))])))->toHaveKey('lines.0.discount')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine($soap, '1')], bill: Discount::amount(10_001))))->toHaveKey('bill_discount')
            ->and(ibRefusals(fn () => ibBuild($this->counter, [new InvoiceRequestLine($soap, '1')], date: '2027-04-01')))->toHaveKey('document_date');
    });
});

it('refuses a bill that mixes prices with and without tax', function () {
    $this->context->run($this->tenant, function () {
        expect(ibRefusals(fn () => ibBuild($this->counter, [
            new InvoiceRequestLine(ibVariant($this->soap), '1'),
            new InvoiceRequestLine(ibVariant($this->bolt), '1'),
        ])))->toBe(['lines' => 'Every item on a bill must have prices that include tax, or every item prices before tax. Bill these items separately.']);

        // Each basis alone is fine.
        expect(ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->bolt), '2')])->pricesIncludeTax)->toBeFalse();
    });
});

it('refuses a bill to a registered buyer while e-invoicing applies, but not to a consumer', function () {
    $this->context->run($this->tenant, function () {
        // Over ₹5 crore in 2025-26: covered from 1 April 2026. Above ₹5
        // crore every line needs 6 digits of HSN (W2a-2), so the soap has them.
        app(EInvoicing::class)->declare($this->owner, $this->company, 2025, 5_000_000_001);
        DB::table('items')->where('id', $this->soap->id)->update(['hsn_code' => '340111']);
        $registered = ibCustomer($this->owner, 'Mumbai Traders', ibGstin('27AAACM1234A1Z'));
        $consumer = ibCustomer($this->owner, 'Ravi Kumar');
        $line = [new InvoiceRequestLine(ibVariant($this->soap), '1')];

        expect(ibRefusals(fn () => ibBuild($this->counter, $line, party: $registered)))->toHaveKey('party_id')
            ->and(ibBuild($this->counter, $line, party: $consumer)->tax->totalPaise)->toBe(10_000)
            ->and(ibBuild($this->counter, $line)->tax->totalPaise)->toBe(10_000);
    });
});

it('asks for HSN codes by turnover: 4 digits to a registered buyer, 6 on every line above ₹5 crore', function () {
    $this->context->run($this->tenant, function () {
        $plain = ibItem($this->owner, 'Plain soap', 'pcs', 'gst_18', 10_000, true, null);
        $registered = ibCustomer($this->owner, 'Mumbai Traders', ibGstin('27AAACM1234A1Z'));
        $soap = [new InvoiceRequestLine(ibVariant($this->soap), '1')];
        $noHsn = [new InvoiceRequestLine(ibVariant($plain), '1')];

        // No declaration: none to a consumer, 4 digits to a registered buyer.
        expect(ibBuild($this->counter, $noHsn)->tax->totalPaise)->toBe(10_000)
            ->and(ibRefusals(fn () => ibBuild($this->counter, $noHsn, party: $registered)))->toBe([
                'lines.0.variant_id' => 'A bill to a GST-registered buyer needs each item\'s HSN code, at least 4 digits. Set it on the item.',
            ])
            ->and(ibBuild($this->counter, $soap, party: $registered)->tax->totalPaise)->toBe(10_000);

        // Up to ₹5 crore declared for 2025-26: the same.
        app(EInvoicing::class)->declare($this->owner, $this->company, 2025, 5_000_000_000);
        expect(ibBuild($this->counter, $noHsn)->tax->totalPaise)->toBe(10_000);

        // Above ₹5 crore for 2024-25, the latest before this bill's year:
        // the 2025-26 correction above still says ₹5 crore, so 4 digits.
        app(EInvoicing::class)->declare($this->owner, $this->company, 2024, 6_000_000_000);
        expect(ibBuild($this->counter, $noHsn)->tax->totalPaise)->toBe(10_000);

        // Corrected above ₹5 crore for 2025-26: 6 digits on every line.
        app(EInvoicing::class)->declare($this->owner, $this->company, 2025, 5_000_000_001, 'Branch sales were left out');
        expect(ibRefusals(fn () => ibBuild($this->counter, $soap)))->toBe([
            'lines.0.variant_id' => 'This business\'s turnover is above ₹5 crore, so every item needs an HSN code of at least 6 digits. Set it on the item.',
        ]);
        DB::table('items')->where('id', $this->soap->id)->update(['hsn_code' => '34011190']);
        expect(ibBuild($this->counter, $soap)->tax->totalPaise)->toBe(10_000);
    });
});

it('refuses a registered buyer\'s bill with exempt and taxable lines, which an unregistered buyer may have', function () {
    $this->context->run($this->tenant, function () {
        $milk = ibItem($this->owner, 'Fresh milk', 'pcs', 'exempt', 5_000, true, '1006');
        $registered = ibCustomer($this->owner, 'Mumbai Traders', ibGstin('27AAACM1234A1Z'));
        $lines = [new InvoiceRequestLine(ibVariant($this->soap), '1'), new InvoiceRequestLine(ibVariant($milk), '1')];

        expect(ibRefusals(fn () => ibBuild($this->counter, $lines, party: $registered)))->toBe(['lines' => 'For a GST-registered buyer, bill exempt items separately.'])
            ->and(ibBuild($this->counter, $lines)->tax->totalPaise)->toBe(15_000)
            ->and(ibBuild($this->counter, [$lines[1]], party: $registered)->tax->exemptPaise)->toBe(5_000);
    });
});

it('asks a bill of ₹50,000 or more to a buyer without a GSTIN for Rule 46(f)\'s details', function () {
    $this->context->run($this->tenant, function () {
        $builder = app(InvoiceBuilder::class);
        $soaps = fn (string $quantity): array => [new InvoiceRequestLine(ibVariant($this->soap), $quantity)];
        $withBuyer = fn (string $quantity, ?Buyer $buyer, ?Party $party = null): InvoiceDraft => $builder->build(new InvoiceRequest((string) Str::uuid7(), $this->counter, '2026-12-10', $soaps($quantity), 10_000, $party?->id, null, $buyer));
        $asked = function (InvoiceDraft $draft) use ($builder): array {
            try {
                $builder->requireBuyerDetails($draft);
            } catch (FieldErrors $e) {
                return array_keys($e->errors);
            }

            return [];
        };

        // ₹49,900 asks nothing; ₹50,000 asks all four.
        expect($asked($withBuyer('499', null)))->toBe([])
            ->and($asked($withBuyer('500', null)))->toBe(['buyer.name', 'buyer.address', 'buyer.delivery_address', 'buyer.state_code']);

        $typed = $withBuyer('500', new Buyer('R. Kumar', '7 Station Road', 'Shop 4, Camp', '27'));
        expect($asked($typed))->toBe([])
            ->and([$typed->buyerName(), $typed->buyerAddress(), $typed->buyerStateCode(), $typed->placeOfSupply])->toBe(['R. Kumar', '7 Station Road', '27', '27']);

        // A consumer chosen gives the name and state; the delivery address
        // is still typed. A registered buyer is asked nothing.
        $consumer = ibCustomer($this->owner, 'Ravi Kumar');
        expect($asked($withBuyer('500', null, $consumer)))->toBe(['buyer.address', 'buyer.delivery_address'])
            ->and($asked($withBuyer('500', new Buyer(null, '9 Hill Road', 'Same', null), $consumer)))->toBe([])
            ->and($asked($withBuyer('500', null, ibCustomer($this->owner, 'Mumbai Traders', ibGstin('27AAACM1234A1Z')))))->toBe([]);

        // A typed state must be a GST state.
        expect(ibRefusals(fn () => $withBuyer('1', new Buyer(null, null, null, '00'))))->toBe(['buyer.state_code' => 'Choose the buyer\'s state from the list.']);
    });
});

it('holds each line’s discounts, its own plus its share of the bill’s, and the bill’s, to the limit', function () {
    $this->context->run($this->tenant, function () {
        $tenSoaps = fn (?Discount $line = null): array => [new InvoiceRequestLine(ibVariant($this->soap), '10', discount: $line)];

        // Gross ₹1,000; the limit is 10% (1000 basis points).
        expect(ibBuild($this->counter, $tenSoaps(Discount::percent(1000)), 1000)->tax->discountPaise)->toBe(10_000)
            ->and(ibRefusals(fn () => ibBuild($this->counter, $tenSoaps(Discount::percent(1001)), 1000)))->toBe([
                'lines.0.discount' => 'The discounts on this line come to 10.01%, above your limit of 10%.',
                'bill_discount' => 'The bill\'s discounts come to 10.01%, above your limit of 10%.',
            ])
            ->and(ibBuild($this->counter, $tenSoaps(), 1000, bill: Discount::percent(1000))->tax->discountPaise)->toBe(10_000)
            ->and(ibRefusals(fn () => ibBuild($this->counter, $tenSoaps(), 1000, bill: Discount::percent(1001))))->toHaveKeys(['lines.0.discount', 'bill_discount']);

        // 6% on the line and 5% on the bill: ₹60 + ₹47 = 10.7%, past the limit though each is within it.
        expect(ibRefusals(fn () => ibBuild($this->counter, $tenSoaps(Discount::percent(600)), 1000, bill: Discount::percent(500))))->toBe([
            'lines.0.discount' => 'The discounts on this line come to 10.7%, above your limit of 10%.',
            'bill_discount' => 'The bill\'s discounts come to 10.7%, above your limit of 10%.',
        ]);

        // A line within the limit can't carry another's excess: 0% and 20% on two lines of ₹1,000 is 10% on the bill.
        expect(ibRefusals(fn () => ibBuild($this->counter, [
            new InvoiceRequestLine(ibVariant($this->soap), '10'),
            new InvoiceRequestLine(ibVariant($this->soap), '10', discount: Discount::percent(2000)),
        ], 1000)))->toBe(['lines.1.discount' => 'The discounts on this line come to 20%, above your limit of 10%.']);
    });
});

it('saves an invoice exactly as built, and a later rate change or a reprint never alters it', function () {
    $this->context->run($this->tenant, function () {
        $store = app(InvoiceStore::class);
        $draft = ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->soap), '2')]);
        $version = $draft->lines[0]->version;

        $invoice = DB::transaction(fn () => $store->insert($draft, 'C1/26-27/00001', $this->owner, null, CarbonImmutable::now(), [new Payment('cash', 20_000)]));
        $line = $invoice->lines->sole();

        expect($invoice->total_paise)->toBe(20_000)
            ->and($invoice->place_of_supply)->toBe('27')
            ->and($invoice->supplier_gstin)->toBe($this->company->gstin)
            ->and($line->only(['hsn_code', 'uqc_code', 'tax_rate_version_id', 'prices_include_tax', 'slab_threshold_paise', 'rate_above', 'cgst_paise', 'total_paise']))->toBe([
                'hsn_code' => '3401', 'uqc_code' => 'PCS', 'tax_rate_version_id' => $version->id, 'prices_include_tax' => true,
                'slab_threshold_paise' => null, 'rate_above' => null, 'cgst_paise' => 1_525, 'total_paise' => 20_000,
            ])
            ->and([$line->tax_rate, $line->cess_rate])->toBe(['18.0000', '0.0000']);

        // The rate goes up to 28% from tomorrow. The database refuses a
        // backdated version by its own clock, not the test's, so tomorrow is
        // the database's tomorrow in India.
        $gst18 = TaxRate::query()->where('system_key', 'gst_18')->sole();
        $tomorrow = (string) DB::scalar("SELECT ((now() AT TIME ZONE 'Asia/Kolkata')::date + 1)::text");
        app(TaxRateService::class)->addVersion($this->owner, $gst18, '28', $tomorrow);

        // And the soap itself moves to 5%: a bill built now is taxed at 5%.
        app(ItemService::class)->update($this->owner, $this->soap, [
            'name' => 'Neem soap', 'category_id' => null, 'brand_id' => null, 'hsn_code' => '3401',
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id, 'prices_include_tax' => true,
        ]);
        $after = ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->soap), '2')]);

        $reprinted = SalesInvoiceLine::query()->whereKey($line->id)->sole();

        expect(Decimal::trim(app(TaxRates::class)->on($gst18, $tomorrow)->rate ?? ''))->toBe('28')
            ->and($after->lines[0]->tax->rate)->toBe('5')
            ->and($reprinted->tax_rate)->toBe('18.0000')
            ->and($reprinted->tax_rate_id)->toBe($gst18->id)
            ->and($reprinted->tax_rate_version_id)->toBe($version->id)
            ->and($reprinted->cgst_paise)->toBe(1_525);

        // Nothing changes it or takes it away, for the runtime user.
        expectSqlState('42501', fn () => DB::table('sales_invoice_lines')->where('id', $line->id)->update(['tax_rate' => '28']));
        expectSqlState('42501', fn () => DB::table('sales_invoices')->where('id', $invoice->id)->update(['total_paise' => 1]));
        expectSqlState('42501', fn () => DB::table('sales_invoice_lines')->where('id', $line->id)->delete());
        expectSqlState('42501', fn () => DB::table('sales_invoices')->where('id', $invoice->id)->delete());
        expect(fn () => $invoice->forceFill(['number' => 'X'])->save())->toThrow(LogicException::class);
    });
});

it('saves exempt, nil-rated and non-GST values apart from the taxable value, and each line\'s tax kind', function () {
    $this->context->run($this->tenant, function () {
        $salt = ibItem($this->owner, 'Rock salt', 'kg', 'exempt', 2_000, true, '1006');
        $draft = ibBuild($this->counter, [new InvoiceRequestLine(ibVariant($this->soap), '1'), new InvoiceRequestLine(ibVariant($salt), '2')]);

        $invoice = DB::transaction(fn () => app(InvoiceStore::class)->insert($draft, 'C1/26-27/00001', $this->owner, null, CarbonImmutable::now(), [new Payment('upi', $draft->tax->totalPaise)]));
        $lines = $invoice->lines->sortBy('line_no')->values();

        expect($invoice->only(['taxable_paise', 'exempt_paise', 'nil_rated_paise', 'non_gst_paise', 'total_paise']))->toBe([
            'taxable_paise' => $lines[0]->taxable_paise, 'exempt_paise' => 4_000, 'nil_rated_paise' => 0, 'non_gst_paise' => 0, 'total_paise' => 14_000,
        ])
            ->and($lines->pluck('tax_kind')->all())->toBe(['taxable', 'exempt'])
            ->and([$lines[1]->tax_rate, $lines[1]->cgst_paise, $lines[1]->taxable_paise])->toBe(['0.0000', 0, 4_000]);

        // The database holds an exempt line to no tax.
        expectSqlState('23514', fn () => DB::table('sales_invoice_lines')->insert([
            ...collect($lines[1]->getAttributes())->except(['id', 'line_no'])->all(),
            'id' => (string) Str::uuid7(), 'line_no' => 3, 'tax_rate' => '5',
        ]));
    });
});

it('refuses a second invoice with the same number in the year', function () {
    $this->context->run($this->tenant, function () {
        $store = app(InvoiceStore::class);
        $line = [new InvoiceRequestLine(ibVariant($this->soap), '1')];
        $paid = [new Payment('cash', 10_000)];
        DB::transaction(fn () => $store->insert(ibBuild($this->counter, $line), 'C1/26-27/00001', $this->owner, null, CarbonImmutable::now(), $paid));

        expectSqlState('23505', fn () => $store->insert(ibBuild($this->counter, $line), 'C1/26-27/00001', $this->owner, null, CarbonImmutable::now(), $paid));
    });
});
