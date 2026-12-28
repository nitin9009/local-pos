<?php

declare(strict_types=1);

use App\Authorization\MembershipService;
use App\Devices\CounterService;
use App\EInvoicing\EInvoicing;
use App\Items\ItemCatalogueService;
use App\Items\ItemService;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Parties\PartyService;
use App\Pins\CashierPins;
use App\Sales\HsnRule;
use App\Settings\SettingsService;
use App\Sync\SyncClock;
use App\Sync\SyncCursors;
use App\Sync\SyncPosition;
use App\Sync\SyncTables;
use App\Tenancy\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * The counter's pull (ADR 0038): cashiers and settings in full first, then
 * the changed masters in sync_seq order, a page at a time; the overlap
 * window by the snapshot the last pull began with; full resync on another
 * epoch, device or a cursor that won't open; tenant isolation; a fixed
 * query count per page.
 *
 * The first page also carries the shop the counter bills as (CounterShop,
 * ADR 0038 amendment of 28 Dec 2026): its own branch's company only.
 *
 * Every test runs inside one transaction, so all its rows share one
 * transaction ID. Where that matters, SyncClock is replaced by one that
 * reports a chosen snapshot: what the database would have said had those
 * rows been committed earlier, or still been open.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Sync shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->cashierUser = User::factory()->create(['name' => 'Chhaya Cashier']);

    $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $company = Company::factory()->create(['state_code' => '27']);
        $this->branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'GWL']);
        $this->counter = app(CounterService::class)->create($this->admin, $this->branch, 'Front', 'F1')->load('branch');

        $this->cashier = Membership::query()->firstOrCreate(['user_id' => $this->cashierUser->id]);
        app(MembershipService::class)->assignRole($this->admin, $this->cashier, Role::query()->with('permissions')->where('system_key', 'cashier')->firstOrFail(), $this->counter);
        app(CashierPins::class)->issueTemporary($this->admin, $this->cashier);

        $this->shirt = spItem($this->admin, 'Shirt');
    });

    [$this->device, $this->token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login', 'sync']);
});

function spItem(User $admin, string $name): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => null,
        'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => 40_000]);
}

/**
 * @return TestResponse<JsonResponse>
 */
function spPull(string $token, ?string $cursor = null): TestResponse
{
    // A failure inside the pull surfaces as itself, not as the tenant
    // clean-up that follows it in the same aborted transaction.
    test()->withoutExceptionHandling();

    return test()->getJson(route('api.v1.sync.pull', $cursor === null ? [] : ['cursor' => $cursor]), ['Authorization' => "Bearer {$token}"]);
}

/**
 * Pulls page after page until the pull is over.
 *
 * @return array{pages: list<array<string, mixed>>, rows: array<string, array<string, array<string, mixed>>>, seen: list<string>, cursor: string}
 */
function spPullAll(string $token, ?string $cursor = null): array
{
    $pages = [];
    $rows = [];
    $seen = [];

    do {
        $page = spPull($token, $cursor)->assertOk()->json();
        expect($page)->not->toHaveKey('full_resync');
        $pages[] = $page;

        foreach ((array) $page['changes'] as $name => $list) {
            foreach ($list as $row) {
                $rows[$name][$row['id']] = $row;
                $seen[] = "{$name}:{$row['id']}";
            }
        }

        $cursor = (string) $page['cursor'];
    } while ($page['has_more'] === true);

    return ['pages' => $pages, 'rows' => $rows, 'seen' => $seen, 'cursor' => $cursor];
}

/** A clock whose snapshot is $snapshot(the test transaction's ID). */
function spClock(Closure $snapshot): void
{
    app()->instance(SyncClock::class, new class(app(DatabaseManager::class), $snapshot) extends SyncClock
    {
        public function __construct(DatabaseManager $db, private readonly Closure $snapshot)
        {
            parent::__construct($db);
        }

        public function snapshot(): string
        {
            return (string) ($this->snapshot)(spOwnXid());
        }
    });
}

/** The snapshot of a pull begun after this test's transaction committed. */
function spClockAfterCommit(): void
{
    spClock(fn (int $xid): string => ($xid + 1).':'.($xid + 1).':');
}

function spOwnXid(): int
{
    return (int) ((array) DB::selectOne('SELECT pg_catalog.txid_current() AS xid'))['xid'];
}

function spCountQueries(Closure $callback): int
{
    $count = 0;
    $counting = true;
    DB::listen(function (QueryExecuted $query) use (&$count, &$counting): void {
        if ($counting) {
            $count++;
        }
    });

    try {
        $callback();
    } finally {
        $counting = false;
    }

    return $count;
}

it('starts a pull with the counter’s cashiers and settings, in full, then the masters, without cost', function () {
    spClockAfterCommit();
    $page = spPull($this->token)->assertOk()->json();

    expect(array_keys($page))->toBe(['cashiers', 'settings', 'shop', 'escrow', 'changes', 'has_more', 'cursor', 'accepted_through'])
        ->and($page['cashiers'])->toBe([[
            'membership_id' => $this->cashier->id,
            'name' => 'Chhaya Cashier',
            'has_pin' => true,
            'pin_version' => 1,
        ]])
        ->and(array_keys($page['settings']))->toBe(['billing.series_format', 'billing.credit_note_series_format', 'billing.bill_of_supply_series_format', 'billing.rounding', 'billing.payment_modes', 'billing.upi_id', 'shifts.required', 'shifts.blind_count', 'shifts.close_tolerance_paise', 'printing.paper', 'counter.scan_max_gap_ms'])
        ->and($page['settings']['billing.series_format'])->toBe('{CTR}/{FY}/{SEQ:5}')
        ->and($page['has_more'])->toBeFalse();

    // Parents first, in the order the counter applies them.
    expect(array_keys($page['changes']))->toBe(array_values(array_intersect(array_keys(SyncTables::PAYLOAD), array_keys($page['changes']))))
        ->and($page['changes'])->toHaveKeys(['units', 'tax_rates', 'tax_rate_versions', 'items', 'item_variants']);

    $variant = collect($page['changes']['item_variants'])->firstWhere('item_id', $this->shirt->id);
    expect(array_keys($variant))->toBe(['id', 'item_id', 'sku', 'options', 'mrp_paise', 'sale_price_paise', 'is_default', 'archived_at'])
        ->and($variant)->toMatchArray(['options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'is_default' => true, 'archived_at' => null])
        ->and(json_encode($page))->not->toContain('cost_paise');
});

/**
 * A company with a GSTIN, another company of the same business, and a
 * device at a counter of the first, with the shop's printed details set.
 *
 * @return array{company: Company, token: string}
 */
function spRegisteredShop(object $test): array
{
    [$company, $counter] = $test->context->run($test->tenant, function () use ($test) {
        $company = Company::factory()->withGstin('27AABCU9603R1Z5')->create([
            'name' => 'Asha Traders', 'legal_name' => 'Asha Traders Private Limited', 'state_code' => '27',
        ]);
        Company::factory()->withGstin('29AABCU9603R1Z1')->create(['name' => 'Asha Bengaluru', 'state_code' => '29']);
        $branch = Branch::factory()->create(['company_id' => $company->id, 'code' => 'PUN']);
        $settings = app(SettingsService::class);
        $settings->set($test->admin, 'business.display_name', $company, 'Asha Fashions');
        $settings->set($test->admin, 'business.address', $branch, '12 FC Road, Pune 411004');
        $settings->set($test->admin, 'business.signatory_name', $branch, 'Ramesh Gupta');

        return [$company, app(CounterService::class)->create($test->admin, $branch, 'Pune front', 'P1')->load('branch')];
    });
    [, $token] = approvedCounterDevice($test->tenant, $counter, ['device', 'pin-login', 'sync']);

    return ['company' => $company, 'token' => $token];
}

it('sends the shop of the counter’s own branch’s company, and nothing of another company', function () {
    spClockAfterCommit();
    ['company' => $company, 'token' => $token] = spRegisteredShop($this);
    $year = EInvoicing::currentFinancialYear();

    $page = spPull($token)->assertOk()->json();

    expect($page['shop'])->toBe([
        'company_id' => $company->id,
        'name' => 'Asha Fashions',
        'legal_name' => 'Asha Traders Private Limited',
        'address' => '12 FC Road, Pune 411004',
        'signatory' => 'Ramesh Gupta',
        'gstin' => '27AABCU9603R1Z5',
        'state_code' => '27',
        'branch_code' => 'PUN',
        'counter_code' => 'P1',
        'six_digit_hsn' => [
            ['financial_year' => $year, 'required' => false],
            ['financial_year' => $year + 1, 'required' => false],
        ],
        'einvoicing_from' => null,
    ])
        ->and(json_encode($page['shop']))->not->toContain('Bengaluru')->not->toContain('29AABCU9603R1Z1');

    // A company without a GSTIN is sent as such: the counter refuses to bill there.
    expect(spPull($this->token)->assertOk()->json('shop'))->toMatchArray([
        'gstin' => null, 'state_code' => '27', 'branch_code' => 'GWL', 'counter_code' => 'F1',
    ]);
});

it('sends whether HSN codes need 6 digits this year and next, and when e-invoicing starts, as billing reads them', function () {
    spClockAfterCommit();
    ['company' => $company, 'token' => $token] = spRegisteredShop($this);
    $year = EInvoicing::currentFinancialYear();
    $einvoicing = app(EInvoicing::class);
    $crore = 1_000_000_000;

    // Last year above ₹5 crore: 6 digits this year and next, e-invoicing from this April.
    $this->context->run($this->tenant, fn () => $einvoicing->declare($this->admin, $company, $year - 1, 5 * $crore + 100));
    expect(spPull($token)->assertOk()->json('shop'))->toMatchArray([
        'six_digit_hsn' => [
            ['financial_year' => $year, 'required' => true],
            ['financial_year' => $year + 1, 'required' => true],
        ],
        'einvoicing_from' => "{$year}-04-01",
    ]);

    // This year's declaration, under ₹5 crore, decides next year's only.
    $this->context->run($this->tenant, fn () => $einvoicing->declare($this->admin, $company, $year, 2 * $crore));
    $shop = spPull($token)->assertOk()->json('shop');
    expect($shop['six_digit_hsn'])->toBe([
        ['financial_year' => $year, 'required' => true],
        ['financial_year' => $year + 1, 'required' => false],
    ])
        ->and($shop['einvoicing_from'])->toBe("{$year}-04-01");

    // The same answer InvoiceBuilder's HsnRule gets on a day in each year.
    $this->context->run($this->tenant, function () use ($einvoicing, $company, $year, $shop) {
        foreach ($shop['six_digit_hsn'] as $index => ['required' => $required]) {
            $day = sprintf('%d-06-01', $year + $index);
            expect(HsnRule::digits(false, $einvoicing->turnoverBefore($company, $day)) === 6)->toBe($required, $day);
        }
    });
});

it('sends customers without email or address, and a party that is no customer as just that', function () {
    spClockAfterCommit();
    [$asha, $supplier] = $this->context->run($this->tenant, fn () => [
        app(PartyService::class)->create($this->admin, [
            'name' => 'Asha Verma', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer',
            'phone' => '98123 45621', 'email' => 'asha@example.com', 'address' => '12 MG Road',
        ]),
        app(PartyService::class)->create($this->admin, [
            'name' => 'Mill Supplies', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered',
        ]),
    ]);

    $customers = collect(spPull($this->token)->assertOk()->json('changes.customers'))->keyBy('id');

    expect($customers[$asha->id])->toBe([
        'id' => $asha->id,
        'is_customer' => true,
        'name' => 'Asha Verma',
        'registration_type' => 'consumer',
        'gstin' => null,
        'state_code' => '27',
        'customer_group_id' => null,
        'phone' => '+919812345621',
        'credit_limit_paise' => null,
        'credit_days' => null,
        'anonymised_at' => null,
        'archived_at' => null,
    ])->and($customers[$supplier->id])->toBe(['id' => $supplier->id, 'is_customer' => false]);
});

it('sends only what changed since the last pull, archived rows as such', function () {
    spClockAfterCommit();
    $brand = $this->context->run($this->tenant, fn () => app(ItemCatalogueService::class)->createBrand($this->admin, 'Acme'));
    $first = spPullAll($this->token);

    expect($first['rows']['brands'])->toHaveKey($brand->id)
        ->and(spPullAll($this->token, $first['cursor'])['rows'])->toBe([]);

    $this->context->run($this->tenant, function () use ($brand) {
        app(ItemCatalogueService::class)->archiveBrand($this->admin, $brand);
        $variant = ItemVariant::query()->where('item_id', $this->shirt->id)->sole();
        app(ItemService::class)->updateVariant($this->admin, $variant, ['sku' => null, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 45_000, 'cost_paise' => 40_000]);
    });

    $second = spPullAll($this->token, $first['cursor']);

    expect(array_keys($second['rows']))->toBe(['brands', 'item_variants'])
        ->and($second['rows']['brands'][$brand->id]['archived_at'])->not->toBeNull()
        ->and(array_values($second['rows']['item_variants'])[0]['sale_price_paise'])->toBe(45_000)
        // A pull's first page always carries the cashiers and settings, even with no changes.
        ->and($second['pages'][0])->toHaveKeys(['cashiers', 'settings']);
});

it('sends again what a transaction still open at the last pull wrote, and nothing for one open elsewhere', function () {
    $brand = $this->context->run($this->tenant, fn () => app(ItemCatalogueService::class)->createBrand($this->admin, 'Late'));

    // The last pull began while this transaction was open: its xid is in
    // the snapshot's in-progress list. That is a late commit: its rows
    // carry sync_seq values the pull has passed.
    spClock(fn (int $xid): string => "{$xid}:".($xid + 1).":{$xid}");
    $first = spPullAll($this->token);

    spClockAfterCommit();
    $again = spPullAll($this->token, $first['cursor']);
    expect($again['rows']['brands'] ?? [])->toHaveKey($brand->id)
        ->and($again['rows']['items'] ?? [])->toHaveKey($this->shirt->id);

    // Now it had committed when that pull began: nothing more.
    expect(spPullAll($this->token, $again['cursor'])['rows'])->toBe([]);

    // Another transaction, long open elsewhere (lower xid, in progress),
    // holds back xmin, but rows of finished ones aren't sent again.
    spClock(fn (int $xid): string => ($xid - 5).':'.($xid + 1).':'.($xid - 5));
    $third = spPullAll($this->token, $again['cursor']);
    spClockAfterCommit();
    expect(spPullAll($this->token, $third['cursor'])['rows'])->toBe([]);
});

it('takes the real snapshot: a transaction open when the pull begins is not visible in it', function () {
    config(['database.connections.sync_probe' => config('database.connections.pgsql')]);
    $probe = DB::connection('sync_probe');
    $probe->beginTransaction();

    try {
        $open = (int) ((array) $probe->selectOne('SELECT pg_catalog.txid_current() AS xid'))['xid'];
        $snapshot = app(SyncClock::class)->snapshot();
        $visible = ((array) DB::selectOne('SELECT pg_catalog.txid_visible_in_snapshot(?, ?::txid_snapshot) AS visible', [$open, $snapshot]))['visible'];

        expect($snapshot)->toMatch(SyncPosition::SNAPSHOT)
            ->and($visible)->toBeFalse()
            ->and(SyncPosition::xmin($snapshot))->toBeLessThanOrEqual($open);
    } finally {
        $probe->rollBack();
        DB::purge('sync_probe');
    }
});

it('pages rows that tie, each exactly once, across tables', function () {
    spClockAfterCommit();
    config(['sync.page_size' => 3]);

    // Seven brands in one transaction: the same transaction ID and the same updated_at.
    $brands = $this->context->run($this->tenant, fn () => collect(range(1, 7))
        ->map(fn (int $n): Brand => app(ItemCatalogueService::class)->createBrand($this->admin, "Brand {$n}"))->pluck('id')->all());
    $pull = spPullAll($this->token);

    expect($pull['seen'])->toBe(array_values(array_unique($pull['seen'])))
        ->and(array_keys($pull['rows']['brands']))->toEqualCanonicalizing($brands)
        ->and(count($pull['pages']))->toBeGreaterThan(3);

    foreach ($pull['pages'] as $number => $page) {
        expect(array_sum(array_map('count', (array) $page['changes'])))->toBeLessThanOrEqual(3)
            ->and(array_key_exists('cashiers', $page))->toBe($number === 0)
            ->and(array_key_exists('shop', $page))->toBe($number === 0);
    }

    // Every row of the business, once.
    $expected = $this->context->run($this->tenant, fn () => collect(SyncTables::PAYLOAD)
        ->map(fn (array $entry): int => DB::table($entry['table'])->count())->filter()->all());
    expect(array_map('count', $pull['rows']))->toBe($expected);
});

it('makes the same number of queries for a page of 3 rows or 40', function () {
    spClockAfterCommit();
    // The first request also records when the device was last seen.
    spPull($this->token)->assertOk();
    $small = spCountQueries(fn () => spPull($this->token)->assertOk());

    $this->context->run($this->tenant, function () {
        foreach (range(1, 40) as $n) {
            app(ItemCatalogueService::class)->createBrand($this->admin, "Brand {$n}");
        }
    });

    expect(spCountQueries(fn () => spPull($this->token)->assertOk()))->toBe($small);
});

it('keeps each business’s rows to its own devices, and refuses another device’s cursor', function () {
    spClockAfterCommit();
    $other = tenantWithRoles('Other shop');
    $otherAdmin = User::factory()->withTwoFactor()->create();
    [$otherCounter, $otherBrand] = $this->context->run($other, function () use ($otherAdmin) {
        giveRole($otherAdmin, 'admin', owner: true);
        $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);

        return [
            app(CounterService::class)->create($otherAdmin, $branch, 'Till', 'T1')->load('branch'),
            app(ItemCatalogueService::class)->createBrand($otherAdmin, 'Theirs'),
        ];
    });
    [, $otherToken] = approvedCounterDevice($other, $otherCounter, ['device', 'pin-login', 'sync']);

    $mine = spPullAll($this->token);
    $theirs = spPullAll($otherToken);
    $myIds = array_merge(...array_values(array_map('array_keys', $mine['rows'])));
    $theirIds = array_merge(...array_values(array_map('array_keys', $theirs['rows'])));

    expect(array_intersect($myIds, $theirIds))->toBe([])
        ->and($theirs['rows']['brands'])->toHaveKey($otherBrand->id)
        ->and($mine['rows']['brands'] ?? [])->not->toHaveKey($otherBrand->id)
        ->and($mine['rows']['items'])->toHaveKey($this->shirt->id);

    // Another business's cursor, and another device's in this business.
    [, $secondToken] = approvedCounterDevice($this->tenant, $this->context->run($this->tenant, fn () => app(CounterService::class)->create($this->admin, $this->branch, 'Back', 'B1')->load('branch')), ['sync']);
    spPull($this->token, $theirs['cursor'])->assertOk()->assertExactJson(['full_resync' => true, 'accepted_through' => 0]);
    spPull($secondToken, $mine['cursor'])->assertOk()->assertExactJson(['full_resync' => true, 'accepted_through' => 0]);
});

it('starts again from zero after a reset, or with a cursor that won’t open', function () {
    spClockAfterCommit();
    $first = spPullAll($this->token);

    $tampered = substr($first['cursor'], 0, -4).(str_ends_with($first['cursor'], 'AAAA') ? 'BBBB' : 'AAAA');

    foreach (['not-a-cursor', 'bad cursor!', $tampered] as $bad) {
        spPull($this->token, $bad)->assertOk()->assertExactJson(['full_resync' => true, 'accepted_through' => 0]);
    }

    // A cursor sealed with the app's own key, not the derived one, doesn't open.
    $plain = rtrim(strtr(encrypt(json_encode((new SyncPosition($this->device->id, $this->tenant->id, '', null, null))->toArray()), false), '+/', '-_'), '=');
    spPull($this->token, $plain)->assertOk()->assertExactJson(['full_resync' => true, 'accepted_through' => 0]);

    expect(Artisan::call('sync:reset', ['tenant' => $this->tenant->id]))->toBe(1)
        ->and(Artisan::call('sync:reset', ['tenant' => $this->tenant->id, '--reason' => 'Database restored']))->toBe(0);

    spPull($this->token, $first['cursor'])->assertOk()->assertExactJson(['full_resync' => true, 'accepted_through' => 0]);

    $epoch = Tenant::query()->findOrFail($this->tenant->id)->syncEpoch();
    $again = spPullAll($this->token);
    expect($epoch)->not->toBe('')
        ->and(app(SyncCursors::class)->open($again['cursor'])?->epoch)->toBe($epoch)
        ->and(DB::table('platform_audit_log')->where('action', 'tenant.sync_reset')->where('subject_id', $this->tenant->id)->count())->toBe(1)
        ->and($this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'tenant.sync_reset')->count()))->toBe(1);
});

it('tells the counter who may no longer sign in, first in every pull', function () {
    spClockAfterCommit();
    $first = spPullAll($this->token);
    expect($first['pages'][0]['cashiers'][0]['pin_version'])->toBe(1);

    // A PIN reset changes the version: the counter wipes that cashier's offline check.
    $this->context->run($this->tenant, fn () => app(CashierPins::class)->issueTemporary($this->admin, $this->cashier));
    $second = spPullAll($this->token, $first['cursor']);
    expect($second['pages'][0]['cashiers'][0]['pin_version'])->toBe(2);

    // Removing the role takes them off the list.
    $this->context->run($this->tenant, fn () => app(MembershipService::class)->removeRole($this->admin, MembershipRole::query()->where('membership_id', $this->cashier->id)->sole()));
    expect(spPullAll($this->token, $second['cursor'])['pages'][0]['cashiers'])->toBe([]);
});

it('refuses a device without the sync ability, and one without a token', function () {
    [, $token] = approvedCounterDevice($this->tenant, $this->counter, ['device', 'pin-login']);

    $this->getJson(route('api.v1.sync.pull'), ['Authorization' => "Bearer {$token}"])->assertForbidden();
    $this->getJson(route('api.v1.sync.pull'))->assertUnauthorized();
});
