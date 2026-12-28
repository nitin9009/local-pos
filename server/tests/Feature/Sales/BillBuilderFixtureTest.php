<?php

declare(strict_types=1);

use App\Business\CompanyService;
use App\Counter\ReceiptBill;
use App\Devices\CounterService;
use App\EInvoicing\EInvoicing;
use App\Items\ItemService;
use App\Masters\DefaultMasters;
use App\Models\Counter;
use App\Models\ItemVariant;
use App\Models\TaxRate;
use App\Models\TaxRateVersion;
use App\Models\Unit;
use App\Models\User;
use App\Parties\CustomerGroupService;
use App\Parties\PartyService;
use App\Pricing\PriceListService;
use App\Sales\Buyer;
use App\Sales\Discount;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Settings\SettingsService;
use App\Support\Decimal;
use App\Support\FieldErrors;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The counter app previews a bill offline with buildBill
 * (packages/ui/src/calc/bill-builder.ts), a port of InvoiceBuilder and
 * ReceiptBill::ofDraft. Both run the cases in tests/Fixtures/
 * bill-builder.json: this makes the fixture's shop, units, rates, items,
 * price list and customers, holds the units and rates it describes to the
 * defaults, and runs each case through the server's builder. The same
 * bill, or the same refusals, or the case fails on one side.
 */

const BILL_FIXTURE_HSN = [
    ['code' => '3401', 'kind' => 'hsn', 'description' => 'SOAP', 'chapter' => '34', 'heading' => '3401', 'subheading' => null],
    ['code' => '340111', 'kind' => 'hsn', 'description' => 'SOAP FOR TOILET USE', 'chapter' => '34', 'heading' => '3401', 'subheading' => '340111'],
    ['code' => '1006', 'kind' => 'hsn', 'description' => 'RICE', 'chapter' => '10', 'heading' => '1006', 'subheading' => null],
    ['code' => '7318', 'kind' => 'hsn', 'description' => 'SCREWS, BOLTS, NUTS', 'chapter' => '73', 'heading' => '7318', 'subheading' => null],
    ['code' => '0401', 'kind' => 'hsn', 'description' => 'MILK AND CREAM', 'chapter' => '04', 'heading' => '0401', 'subheading' => null],
    ['code' => '6205', 'kind' => 'hsn', 'description' => 'MEN\'S SHIRTS', 'chapter' => '62', 'heading' => '6205', 'subheading' => null],
];

/**
 * @return array<string, mixed>
 */
function billFixture(): array
{
    /** @var array<string, mixed> $fixture */
    // By path, not base_path(): Pest reads the cases before the app boots.
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/bill-builder.json'), true, 64, JSON_THROW_ON_ERROR);

    return $fixture;
}

/** Basis points as the percent a price list stores: 500 is "5". */
function bfPercent(int $basisPoints): string
{
    return (string) Decimal::trim(sprintf('%d.%02d', intdiv($basisPoints, 100), $basisPoints % 100));
}

/**
 * @param  array{basis_points: int}|array{paise: int}|null  $discount
 */
function bfDiscount(?array $discount): ?Discount
{
    return match (true) {
        $discount === null => null,
        isset($discount['basis_points']) => Discount::percent($discount['basis_points']),
        default => Discount::amount($discount['paise']),
    };
}

beforeEach(function () {
    // The HSN library is a platform table only the owner role writes. The
    // codes this test needs that aren't there are added for it, and only
    // those are removed afterwards (as InvoiceBuilderTest).
    $library = DB::connection(HsnImport::CONNECTION)->table('hsn_codes');
    $codes = array_column(BILL_FIXTURE_HSN, 'code');
    $there = $library->whereIn('code', $codes)->pluck('code')->all();
    $this->addedHsn = array_values(array_diff($codes, $there));
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')
        ->insert(array_values(array_filter(BILL_FIXTURE_HSN, fn (array $row): bool => in_array($row['code'], $this->addedHsn, true))));

    $fixture = billFixture();
    $this->travelTo(CarbonImmutable::parse($fixture['date'].' 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Fixture shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();

    $made = $this->context->run($this->tenant, function () use ($fixture): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Fixture Stores', 'gstin' => '27AAACA1234A1ZK', 'state_code' => $fixture['shop']['state_code']]);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');
        $counter = app(CounterService::class)->create($this->owner, $branch, 'Counter 1', 'C1');
        $items = app(ItemService::class);
        $variants = [];
        $packs = [];
        $itemsByKey = [];

        foreach ($fixture['items'] as $key => $item) {
            $made = $items->create($this->owner, [
                'name' => $item['name'],
                'kind' => 'goods',
                'category_id' => null,
                'brand_id' => null,
                'hsn_code' => $item['hsn'],
                'tax_rate_id' => TaxRate::query()->where('system_key', $item['rate'])->sole()->id,
                'base_unit_id' => Unit::query()->where('system_key', $item['unit'])->sole()->id,
                'prices_include_tax' => $item['prices_include_tax'],
            ], ['sku' => null, 'options' => $item['options'], 'mrp_paise' => null, 'sale_price_paise' => $item['sale_paise'], 'cost_paise' => null]);
            $itemsByKey[$key] = $made;
            $variants[$key] = ItemVariant::query()->where('item_id', $made->id)->where('is_default', true)->sole()->id;

            foreach ($item['packs'] as $packKey => $pack) {
                $packs[$packKey] = $items->addPack($this->owner, $made, Unit::query()->where('system_key', $pack['unit'])->sole(), $pack['factor'], $pack['purpose'], $pack['price_paise'])->id;
            }
        }

        $lists = app(PriceListService::class);
        $groups = [];

        foreach ($fixture['lists'] as $key => $list) {
            $made = $lists->create($this->owner, ucfirst($key), $list['discount_basis_points'] === null ? null : bfPercent($list['discount_basis_points']), $list['round_to_rupee']);

            foreach ($list['fixed'] as $itemKey => $prices) {
                $lists->setPrices($this->owner, $made, $itemsByKey[$itemKey], array_map(fn (string $packKey, int $paise): array => [
                    'variant_id' => $variants[$itemKey],
                    'pack_id' => $packKey === '' ? null : $packs[$packKey],
                    'price_paise' => $paise,
                ], array_keys($prices), array_values($prices)));
            }

            $groups[$key] = app(CustomerGroupService::class)->create($this->owner, ucfirst($key).' buyers');
            $lists->addGroup($this->owner, $made, $groups[$key]);
        }

        $customers = [];

        foreach ($fixture['customers'] as $key => $customer) {
            $party = app(PartyService::class)->create($this->owner, [
                'name' => $customer['name'],
                'is_customer' => $customer['is_customer'],
                'is_supplier' => ! $customer['is_customer'],
                'registration_type' => $customer['gstin'] !== null ? 'regular' : ($customer['is_customer'] ? 'consumer' : 'unregistered'),
                'gstin' => $customer['gstin'],
                'customer_group_id' => $customer['list'] === null ? null : $groups[$customer['list']]->id,
            ]);
            expect($party->state_code)->toBe($customer['state_code'], "{$key}'s state");
            $customers[$key] = $party->id;
        }

        return compact('company', 'counter', 'variants', 'packs', 'customers');
    });

    foreach ($made as $key => $value) {
        $this->{$key} = $value;
    }
});

afterEach(function () {
    $runtime = DB::connection();

    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', $this->addedHsn)->delete();
});

it('describes the default units and tax rates the cases use', function () {
    $fixture = billFixture();

    $this->context->run($this->tenant, function () use ($fixture) {
        foreach ($fixture['units'] as $key => $unit) {
            $made = Unit::query()->where('system_key', $key)->sole();
            expect([
                'uqc' => $made->uqc_code,
                'decimals' => $made->decimals,
                'shown' => DefaultMasters::shownSymbol($made->system_key, $made->symbol),
                'per_shown' => DefaultMasters::shownPerSymbol($made->system_key, $made->symbol),
            ])->toBe($unit, $key);
        }

        foreach ($fixture['rates'] as $key => $rate) {
            $made = TaxRate::query()->where('system_key', $key)->sole();
            $versions = TaxRateVersion::query()->where('tax_rate_id', $made->id)->orderByDesc('effective_from')->get()
                ->map(fn (TaxRateVersion $version): array => [
                    'effective_from' => $version->effective_from->toDateString(),
                    'rate' => Decimal::trim($version->rate),
                    'cess_rate' => Decimal::trim($version->cess_rate),
                    'slab_threshold_paise' => $version->slab_threshold_paise,
                    'rate_above' => $version->rate_above === null ? null : Decimal::trim($version->rate_above),
                ])->all();

            expect($made->kind)->toBe($rate['kind'], $key)
                ->and($versions)->toBe($rate['versions'], $key);
        }
    });
});

it('builds each case as the counter’s bill builder does', function (array $case) {
    $fixture = billFixture();

    $this->context->run($this->tenant, function () use ($fixture, $case) {
        $einvoicing = app(EInvoicing::class);

        if ($case['turnover_above_5_crore']) {
            // ₹6 crore for 2025-26: 6-digit HSN codes, and e-invoicing from 1 April 2026.
            $einvoicing->declare($this->owner, $this->company, 2025, 6_000_000_000);
        }

        $pan = (string) EInvoicing::panOf($this->company);
        expect($einvoicing->coverage([$pan])[$pan])->toBe($case['einvoicing_from']);

        app(SettingsService::class)->set($this->owner, 'billing.rounding', $this->company, $case['rounding']);

        $lines = array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(
            $this->variants[$line['item']] ?? (string) Str::uuid7(),
            $line['quantity'],
            $line['pack'] === null ? null : $this->packs[$line['pack']],
            bfDiscount($line['discount']),
        ), $case['lines']);

        /** @var Counter $counter */
        $counter = Counter::query()->findOrFail($this->counter->id);
        $request = new InvoiceRequest(
            (string) Str::uuid7(),
            $counter,
            $fixture['date'],
            $lines,
            $case['max_discount_basis_points'],
            $case['customer'] === null ? null : $this->customers[$case['customer']],
            bfDiscount($case['bill_discount']),
            $case['buyer_state_code'] === null ? null : new Buyer(null, null, null, $case['buyer_state_code']),
        );

        try {
            $bill = ReceiptBill::ofDraft(app(InvoiceBuilder::class)->build($request));
        } catch (FieldErrors $refused) {
            expect($case)->toHaveKey('errors')
                ->and($refused->errors)->toEqual($case['errors']);

            return;
        }

        // The fixture names variants by their item's key.
        $keys = array_flip($this->variants);
        $bill['lines'] = array_map(fn (array $line): array => [...$line, 'variant_id' => $keys[$line['variant_id']]], $bill['lines']);

        expect($case)->not->toHaveKey('errors')
            ->and($bill)->toBe($case['bill']);
    });
})->with(fn (): array => array_combine(
    array_map(fn (array $case): string => $case['name'], billFixture()['cases']),
    array_map(fn (array $case): array => [$case], billFixture()['cases']),
));
