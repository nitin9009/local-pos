<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Authorization\RolePermissions;
use App\Business\CompanyService;
use App\Http\Controllers\Stock\StockController;
use App\Items\ItemService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Godown;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Role;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Stock\OpeningStock;
use App\Stock\StockAccess;
use App\Stock\StockLedger;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Reading the stock ledger (ADR 0032): what a branch has on hand on a day,
 * the variants below zero, each variant's moves with a running balance,
 * and the item page's stock at each branch. stock.view at the branch;
 * values only where see_cost_and_margin allows.
 *
 * Nothing posts stock out yet except a reversal, so moves out are written
 * raw here, into a voucher whose move count is unknown: the deferred value
 * and count checks never run in the test's own transaction.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Stock reads shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->keeper = User::factory()->create();
    $this->accountant = User::factory()->create();
    $this->viewer = User::factory()->create();
    $this->outsider = User::factory()->create();

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'state_code' => '27']);
        $gwalior = $companies->createBranch($this->owner, $company, 'Gwalior', 'GWL');
        $indore = $companies->createBranch($this->owner, $company, 'Indore', 'IND');
        giveRole($this->keeper, 'inventory', $gwalior);
        giveRole($this->accountant, 'accountant', $company);
        giveRole($this->viewer, srRole('Stock viewer', ['stock.view', 'items.view']), $gwalior);
        giveRole($this->outsider, srRole('Item viewer', ['items.view']), $gwalior);

        return [
            'company' => $company,
            'gwalior' => $gwalior,
            'indore' => $indore,
            'rice' => srItem($this->owner, 'Basmati rice', 'kg', 9_000),
            'soap' => srItem($this->owner, 'Neem soap', 'pcs', 4_000),
            'service' => srItem($this->owner, 'Alteration', 'nos', 10_000, 'service'),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }
});

function srItem(User $admin, string $name, string $unit, ?int $cost, string $kind = 'goods'): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => $kind,
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => null,
        'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => $cost]);
}

/** @param list<string> $permissions */
function srRole(string $name, array $permissions): Role
{
    $role = Role::query()->create(['name' => $name, 'level' => 3, 'scope_type' => Role::SCOPE_BRANCH, 'limits' => roleLimits()]);
    RolePermissions::insert($role, $permissions);

    return $role->load('permissions');
}

function srVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

function srMain(Branch $branch): Godown
{
    return Godown::query()->where('branch_id', $branch->id)->where('code', Godown::MAIN)->sole();
}

/** @param array<string, string> $quantities item name => quantity, at the saved cost */
function srOpening(User $actor, Branch $branch, array $quantities): Voucher
{
    $rows = [];

    foreach ($quantities as $name => $quantity) {
        $item = Item::query()->where('name', $name)->sole();
        $rows[] = ['variant_id' => srVariant($item)->id, 'quantity' => $quantity, 'pack_id' => null, 'rate' => null];
    }

    return app(OpeningStock::class)->post($actor, $branch, (string) Str::uuid7(), $rows, 'Counted on 31 March');
}

/**
 * A voucher on $date with moves written raw, $moves as [godown, variant,
 * quantity, value]: the only way stock goes out until sales and
 * adjustments come.
 *
 * @param  list<array{0: Godown, 1: ItemVariant, 2: string, 3: int}>  $moves
 */
function srRawMoves(Company $company, string $date, array $moves): string
{
    $id = (string) Str::uuid7();

    DB::table('vouchers')->insert([
        'id' => $id,
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'financial_year_id' => FinancialYear::query()->where('company_id', $company->id)->value('id'),
        'kind' => 'journal',
        'number' => 'T/'.substr($id, -8),
        'document_date' => $date,
        'posting_date' => $date,
        'reported_late' => false,
        'source_type' => 'journal_entry',
        'source_id' => (string) Str::uuid7(),
        'action' => 'post',
        'content_hash' => str_repeat('a', 64),
        'line_count' => 2,
        'stock_move_count' => count($moves),
        'total_paise' => 100,
        'posted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('stock_moves')->insert(array_map(fn (array $move, int $index): array => [
        'id' => (string) Str::uuid7(),
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'voucher_id' => $id,
        'line_no' => $index + 1,
        'posting_date' => $date,
        'godown_id' => $move[0]->id,
        'variant_id' => $move[1]->id,
        'quantity' => $move[2],
        'value_paise' => $move[3],
        'created_at' => now(),
        'updated_at' => now(),
    ], $moves, array_keys($moves)));

    return $id;
}

/** @return array<string, mixed> */
function srProps(TestResponse $response): array
{
    $response->assertOk();

    return $response->viewData('page')['props'];
}

/** Runs $callback and counts its queries. */
function srQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
    }
}

it('lists the summary by item name, then variant options, whatever the case', function () {
    $this->context->run($this->tenant, function () {
        $godown = srMain($this->gwalior);
        $shirt = srItem($this->owner, 'cotton shirt', 'pcs', 100);
        $large = app(ItemService::class)->addVariant($this->owner, $shirt, ['sku' => null, 'options' => ['Size' => 'L'], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => 100], ['Size' => 'M']);
        $moves = [[$godown, srVariant(srItem($this->owner, 'Zeera', 'kg', 100)), '1', 100]];
        $moves[] = [$godown, $large, '1', 100];
        $moves[] = [$godown, srVariant(srItem($this->owner, 'Amla candy', 'kg', 100)), '1', 100];
        $moves[] = [$godown, srVariant($shirt), '1', 100];

        srRawMoves($this->company, '2026-12-01', $moves);
    });

    $rows = srProps($this->actingAs($this->keeper)->get(route('stock.index')))['summary']['rows'];
    expect(array_map(fn (array $row): array => [$row['item'], $row['variant']], $rows))->toBe([
        ['Amla candy', null],
        ['cotton shirt', 'L'],
        ['cotton shirt', 'M'],
        ['Zeera', null],
    ]);
});

it('says what a branch has on hand on a day, and which variants are below zero', function () {
    $this->context->run($this->tenant, function () {
        srOpening($this->keeper, $this->gwalior, ['Basmati rice' => '12.5', 'Neem soap' => '3']);
        srOpening($this->owner, $this->indore, ['Basmati rice' => '5']);
        // 5 soaps out at Gwalior on 1 Dec: 2 below zero from then.
        srRawMoves($this->company, '2026-12-01', [[srMain($this->gwalior), srVariant($this->soap), '-5', -20_000]]);

        $ledger = app(StockLedger::class);
        $rice = srVariant($this->rice)->id;
        $soap = srVariant($this->soap)->id;
        $byVariant = fn (array $rows): array => collect($rows)->keyBy('variant_id')->map(fn (array $row): array => [$row['quantity'], $row['value_paise']])->all();

        expect($byVariant($ledger->onHand($this->gwalior, '2026-12-10')))->toEqual([$rice => [12_500, 112_500], $soap => [-2_000, -8_000]])
            ->and($byVariant($ledger->onHand($this->gwalior, '2026-11-30')))->toEqual([$rice => [12_500, 112_500], $soap => [3_000, 12_000]])
            ->and($byVariant($ledger->onHand($this->gwalior, '2026-03-31')))->toEqual([])
            ->and($byVariant($ledger->onHand($this->indore, '2026-12-10')))->toEqual([$rice => [5_000, 45_000]])
            ->and($byVariant($ledger->onHand($this->gwalior, '2026-12-10', belowZero: true)))->toEqual([$soap => [-2_000, -8_000]])
            ->and($ledger->belowZeroCount($this->gwalior, '2026-12-10'))->toBe(1)
            ->and($ledger->belowZeroCount($this->gwalior, '2026-11-30'))->toBe(0)
            ->and($ledger->belowZeroCount($this->indore, '2026-12-10'))->toBe(0)
            ->and($ledger->onHand($this->gwalior, '2026-12-10', variantIds: []))->toBe([]);
    });

    // The page: values for those who may see costs.
    $props = srProps($this->actingAs($this->keeper)->get(route('stock.index')));
    expect($props['branches'])->toBe([['id' => $this->gwalior->id, 'name' => 'Gwalior']])
        ->and($props['canSeeCost'])->toBeTrue()
        ->and($props['summary']['branch_id'])->toBe($this->gwalior->id)
        ->and($props['summary']['as_on'])->toBe('2026-12-10')
        ->and($props['summary']['below_zero_count'])->toBe(1)
        ->and($props['summary']['next'])->toBeNull()
        ->and(collect($props['summary']['rows'])->keyBy('item')->map(fn (array $row): array => [$row['quantity'], $row['unit'], $row['per_unit'], $row['below_zero'], $row['value_paise']])->all())
        ->toEqual(['Basmati rice' => ['12.5', 'kg', 'kg', false, 112_500], 'Neem soap' => ['-2', 'pcs', 'pc', true, -8_000]]);

    // Below zero only; a day before; a search.
    $below = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['below_zero' => 1])));
    expect(array_column($below['summary']['rows'], 'item'))->toBe(['Neem soap'])
        ->and($below['summary']['below_zero'])->toBeTrue();
    $before = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['as_on' => '2026-11-30', 'below_zero' => 1])));
    expect($before['summary']['rows'])->toBe([])
        ->and($before['summary']['below_zero_count'])->toBe(0);
    $searched = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['search' => 'Neem'])));
    expect(array_column($searched['summary']['rows'], 'item'))->toBe(['Neem soap']);
    $none = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['search' => 'Alteration'])));
    expect($none['summary']['rows'])->toBe([]);

    // No values without see_cost_and_margin; each branch for a company role.
    $blind = srProps($this->actingAs($this->viewer)->get(route('stock.index')));
    expect($blind['canSeeCost'])->toBeFalse()
        ->and(array_column($blind['summary']['rows'], 'value_paise'))->toBe([null, null]);
    $indore = srProps($this->actingAs($this->accountant)->get(route('stock.index', ['branch' => $this->indore->id])));
    expect(array_column($indore['branches'], 'name'))->toBe(['Gwalior', 'Indore'])
        ->and(array_column($indore['summary']['rows'], 'quantity'))->toBe(['5']);
});

it('pages the summary by variant', function () {
    $this->context->run($this->tenant, function () {
        $items = [];

        foreach (range(1, StockLedger::SUMMARY_PAGE + 1) as $n) {
            $items[] = [srMain($this->gwalior), srVariant(srItem($this->owner, "Item {$n}", 'pcs', 100)), '1', 100];
        }

        srRawMoves($this->company, '2026-12-01', $items);
    });

    $first = srProps($this->actingAs($this->keeper)->get(route('stock.index')));
    expect($first['summary']['rows'])->toHaveCount(StockLedger::SUMMARY_PAGE)
        ->and($first['summary']['later_page'])->toBeFalse()
        ->and($first['summary']['next'])->toBe($first['summary']['rows'][StockLedger::SUMMARY_PAGE - 1]['variant_id']);

    $second = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['after' => $first['summary']['next']])));
    expect($second['summary']['rows'])->toHaveCount(1)
        ->and($second['summary']['later_page'])->toBeTrue()
        ->and($second['summary']['next'])->toBeNull();

    // By name, as the database sorts text, and each item once.
    $names = [...array_column($first['summary']['rows'], 'item'), ...array_column($second['summary']['rows'], 'item')];
    $sorted = DB::select('SELECT name FROM unnest(?::text[]) AS name ORDER BY lower(name)', ['{"'.implode('","', $names).'"}']);
    expect($names)->toBe(array_column($sorted, 'name'))
        ->and(array_unique($names))->toHaveCount(StockLedger::SUMMARY_PAGE + 1);

    // A search that finds more goods than it narrows to says so.
    $searched = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['search' => 'Item'])))['summary'];
    expect($searched['search_limited'])->toBe(StockController::SEARCHED)
        ->and($searched['rows'])->toHaveCount(StockController::SEARCHED);
    expect(srProps($this->actingAs($this->keeper)->get(route('stock.index', ['search' => 'Item 101'])))['summary']['search_limited'])->toBeNull();
});

it('shows a variant’s moves with a running balance, in and out, and what was on hand before', function () {
    $original = $this->context->run($this->tenant, function () {
        $original = srOpening($this->keeper, $this->gwalior, ['Basmati rice' => '50']);
        // Reversed after 1 Apr was locked: dated 1 Apr, posted on 2 Apr.
        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-04-01');
        app(PostingService::class)->reverse($this->accountant, $original, '2026-04-01', 'Counted twice', postOnFirstOpenDay: true);

        return $original;
    });
    $rice = $this->context->run($this->tenant, fn () => srVariant($this->rice));

    $props = srProps($this->actingAs($this->accountant)->get(route('stock.ledger', ['variant' => $rice->id, 'branch' => $this->gwalior->id])));
    expect($props['subject'])->toEqual([
        'variant_id' => $rice->id,
        'item_id' => $this->rice->id,
        'item' => 'Basmati rice',
        'variant' => null,
        'sku' => null,
        'unit' => 'kg',
        'per_unit' => 'kg',
        'archived' => false,
    ]);
    $statement = $props['statement'];
    expect([$statement['from'], $statement['to'], $statement['opening'], $statement['in'], $statement['out'], $statement['closing'], $statement['brought_forward'], $statement['next']])
        ->toBe(['2026-04-01', '2026-12-10', '0', '50', '50', '0', null, null])
        ->and([$statement['opening_value_paise'], $statement['closing_value_paise'], $statement['brought_forward_value_paise']])->toBe([0, 0, null])
        ->and(array_map(fn (array $line): array => [
            $line['number'], $line['kind'], $line['posting_date'], $line['document_date'], $line['reported_late'],
            $line['quantity'], $line['balance'], $line['value_paise'], $line['value_balance_paise'], $line['link'], $line['godown'],
        ], $statement['lines']))
        ->toBe([
            [$original->number, 'opening_stock', '2026-04-01', '2026-04-01', false, '50', '50', 450_000, 450_000, true, 'Main godown'],
            [$statement['lines'][1]['number'], 'reversal', '2026-04-02', '2026-04-01', true, '-50', '0', -450_000, 0, true, 'Main godown'],
        ]);

    // Up to 1 Apr: the value on hand is the opening stock's.
    $first = srProps($this->actingAs($this->accountant)->get(route('stock.ledger', ['variant' => $rice->id, 'to' => '2026-04-01'])))['statement'];
    expect([$first['closing'], $first['closing_value_paise']])->toBe(['50', 450_000]);

    // Inventory staff can't open vouchers; a viewer sees no values.
    $keeper = srProps($this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => $rice->id])));
    expect(array_column($keeper['statement']['lines'], 'link'))->toBe([false, false]);
    $blind = srProps($this->actingAs($this->viewer)->get(route('stock.ledger', ['variant' => $rice->id])));
    expect(array_column($blind['statement']['lines'], 'value_paise'))->toBe([null, null])
        ->and(array_column($blind['statement']['lines'], 'value_balance_paise'))->toBe([null, null])
        ->and([$blind['statement']['opening_value_paise'], $blind['statement']['closing_value_paise']])->toBe([null, null]);

    // From 2 Apr: the opening stock is before it, worth ₹4,500.
    $later = srProps($this->actingAs($this->accountant)->get(route('stock.ledger', ['variant' => $rice->id, 'from' => '2026-04-02'])))['statement'];
    expect([$later['opening'], $later['opening_value_paise'], $later['closing'], $later['closing_value_paise']])->toBe(['50', 450_000, '0', 0])
        ->and(array_column($later['lines'], 'value_balance_paise'))->toBe([0]);

    // An end before the start is refused by its field.
    $this->actingAs($this->accountant)->from(route('stock.index'))
        ->get(route('stock.ledger', ['variant' => $rice->id, 'from' => '2026-06-01', 'to' => '2026-05-01']))
        ->assertSessionHasErrors(['to' => 'Choose an end date on or after the start date.']);
});

it('pages a variant’s ledger, carrying the balance forward', function () {
    $soap = $this->context->run($this->tenant, function () {
        srOpening($this->keeper, $this->gwalior, ['Neem soap' => '3']);
        $soap = srVariant($this->soap);
        $godown = srMain($this->gwalior);
        srRawMoves($this->company, '2026-12-01', array_map(fn (int $n): array => [$godown, $soap, '1', 4_000], range(1, StockLedger::LEDGER_PAGE)));
        srRawMoves($this->company, '2026-12-05', [[$godown, $soap, '-110', -440_000]]);

        return $soap;
    });

    // The opening stock, then 99 of the moves in: 102 on hand.
    $first = srProps($this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => $soap->id])))['statement'];
    expect($first['lines'])->toHaveCount(StockLedger::LEDGER_PAGE)
        ->and($first['lines'][StockLedger::LEDGER_PAGE - 1]['balance'])->toBe('102')
        ->and([$first['in'], $first['out'], $first['closing']])->toBe(['103', '110', '-7'])
        ->and($first['next'])->toBe(['date' => '2026-12-01', 'id' => $first['lines'][StockLedger::LEDGER_PAGE - 1]['id']]);

    $second = srProps($this->actingAs($this->keeper)->get(route('stock.ledger', [
        'variant' => $soap->id,
        'after_date' => $first['next']['date'],
        'after' => $first['next']['id'],
    ])))['statement'];
    expect($second['brought_forward'])->toBe('102')
        ->and($second['brought_forward_value_paise'])->toBe(408_000)
        ->and(array_column($second['lines'], 'balance'))->toBe(['103', '-7'])
        ->and(array_column($second['lines'], 'value_balance_paise'))->toBe([412_000, -28_000])
        ->and($second['closing_value_paise'])->toBe(-28_000)
        ->and($second['next'])->toBeNull();

    // The summary agrees: 7 below zero.
    $summary = srProps($this->actingAs($this->keeper)->get(route('stock.index', ['below_zero' => 1])))['summary'];
    expect(array_column($summary['rows'], 'quantity'))->toBe(['-7']);
});

it('needs stock.view at the branch, and lets support mode read it', function () {
    $rice = $this->context->run($this->tenant, fn () => srVariant($this->rice));
    $service = $this->context->run($this->tenant, fn () => srVariant($this->service));

    $this->actingAs($this->outsider)->get(route('stock.index'))->assertForbidden();
    $this->actingAs($this->outsider)->get(route('stock.ledger', ['variant' => $rice->id]))->assertForbidden();
    $this->actingAs($this->keeper)->get(route('stock.index', ['branch' => $this->indore->id]))->assertNotFound();
    $this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => $rice->id, 'branch' => $this->indore->id]))->assertNotFound();
    $this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => $service->id]))->assertNotFound();
    $this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => (string) Str::uuid7()]))->assertNotFound();

    // Support mode reads stock as any *.view, and never changes it.
    $this->context->run($this->tenant, function () {
        $superAdmin = User::factory()->superAdmin()->create();
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        app(SupportContext::class)->start($session, []);

        try {
            expect(app(StockAccess::class)->canView($superAdmin, $this->indore))->toBeTrue()
                ->and(app(StockAccess::class)->canAdjust($superAdmin, $this->indore))->toBeFalse();
        } finally {
            app(SupportContext::class)->clear();
        }
    });
});

it('reads the summary and a ledger in the same number of queries however many rows', function () {
    $this->context->run($this->tenant, function () {
        srOpening($this->keeper, $this->gwalior, ['Basmati rice' => '1']);
    });
    $rice = $this->context->run($this->tenant, fn () => srVariant($this->rice));
    $this->actingAs($this->keeper)->get(route('stock.index'))->assertOk();

    $summaryOne = srQueries(fn () => $this->actingAs($this->keeper)->get(route('stock.index'))->assertOk());
    $ledgerOne = srQueries(fn () => $this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => $rice->id]))->assertOk());

    $this->context->run($this->tenant, function () use ($rice) {
        $godown = srMain($this->gwalior);
        $moves = [[$godown, $rice, '2', 18_000]];

        foreach (range(1, 5) as $n) {
            $moves[] = [$godown, srVariant(srItem($this->owner, "Spice {$n}", 'kg', 100)), '1', 100];
        }

        srRawMoves($this->company, '2026-12-01', $moves);
        srRawMoves($this->company, '2026-12-02', [[$godown, $rice, '-1', -9_000]]);
    });

    expect(srQueries(fn () => $this->actingAs($this->keeper)->get(route('stock.index'))->assertOk()))->toBe($summaryOne)
        ->and(srQueries(fn () => $this->actingAs($this->keeper)->get(route('stock.ledger', ['variant' => $rice->id]))->assertOk()))->toBe($ledgerOne)
        ->and($summaryOne)->toBeLessThanOrEqual(30)
        ->and($ledgerOne)->toBeLessThanOrEqual(30);
});

it('shows an item’s stock at each branch the user can see stock at', function () {
    $this->context->run($this->tenant, function () {
        srOpening($this->keeper, $this->gwalior, ['Basmati rice' => '12.5']);
        srOpening($this->owner, $this->indore, ['Basmati rice' => '5']);
    });
    $rice = $this->context->run($this->tenant, fn () => srVariant($this->rice));

    $keeper = srProps($this->actingAs($this->keeper)->get(route('items.edit', $this->rice->id)));
    expect($keeper['stock'])->toEqual([
        'unit' => 'kg',
        'per_unit' => 'kg',
        'rows' => [[
            'branch_id' => $this->gwalior->id,
            'branch' => 'Gwalior',
            'variant_id' => $rice->id,
            'variant' => null,
            'quantity' => '12.5',
            'below_zero' => false,
            'value_paise' => 112_500,
        ]],
    ]);

    $owner = srProps($this->actingAs($this->owner)->get(route('items.edit', $this->rice->id)));
    expect(collect($owner['stock']['rows'])->pluck('quantity', 'branch')->all())->toEqual(['Gwalior' => '12.5', 'Indore' => '5']);

    $blind = srProps($this->actingAs($this->viewer)->get(route('items.edit', $this->rice->id)));
    expect(array_column($blind['stock']['rows'], 'value_paise'))->toBe([null]);

    // No stock.view anywhere: no stock; a service has none.
    expect(srProps($this->actingAs($this->outsider)->get(route('items.edit', $this->rice->id)))['stock'])->toBeNull()
        ->and(srProps($this->actingAs($this->owner)->get(route('items.edit', $this->service->id)))['stock'])->toBeNull();
});

it('lists the stock summary in the menu for those who may see stock', function () {
    $menu = fn (User $user): array => collect(srProps($this->actingAs($user)->get(route('items.index')))['navigation'])->pluck('href')->all();
    $stock = route('stock.index', absolute: false);

    expect($menu($this->keeper))->toContain($stock)
        ->and($menu($this->outsider))->not->toContain($stock);
});
