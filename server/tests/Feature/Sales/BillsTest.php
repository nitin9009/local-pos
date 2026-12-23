<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Authorization\RoleService;
use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Counter\WebCounterSales;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Branch;
use App\Models\Counter;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Notice;
use App\Models\Party;
use App\Models\Role;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Notices\Notices;
use App\Parties\PartyService;
use App\Sales\BillList;
use App\Sales\BillView;
use App\Sales\DocumentKind;
use App\Sales\InvoiceBuilder;
use App\Sales\InvoiceRequest;
use App\Sales\InvoiceRequestLine;
use App\Sales\InvoiceStore;
use App\Sales\Payment;
use App\Sales\ShopDetails;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Shifts\CounterShifts;
use App\Stock\OpeningStock;
use App\SupportAccess\SupportContext;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Bills and credit notes in the back office (S8, ADR 0043): lists per
 * branch with their filters and review flags, each document's view, and
 * copies that are marked, counted and audited. Rights by branch or
 * counter: sales.view to see, sales.reprint to print a copy.
 *
 * Gwalior Stores (Madhya Pradesh, 23) sells shirt L at ₹799 (5%, HSN 6109)
 * and toor dal at ₹140 a kg (exempt, HSN 0713) at WEB1 and WEB2, both at
 * Lashkar; Indore Traders has its own branch and counter.
 */

const BILLS_HSN_CODES = ['6109', '0713'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
        ['code' => '0713', 'kind' => 'hsn', 'description' => 'DRIED LEGUMINOUS VEGETABLES, SHELLED', 'chapter' => '07', 'heading' => '0713', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Bills shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->manager = User::factory()->create(['name' => 'Meena Manager']);
    $this->counterManager = User::factory()->create(['name' => 'Kiran Manager']);
    $this->accountant = User::factory()->withTwoFactor()->create(['name' => 'Asha Accountant']);
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);
    // Sees bills at Lashkar and nothing more: no copies, no costs, no phone numbers.
    $this->viewer = User::factory()->create(['name' => 'Sunil Viewer']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        app(SettingsService::class)->set($this->owner, 'shifts.required', null, false);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => bvGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $web = app(CounterService::class)->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $web2 = app(CounterService::class)->create($this->owner, $branch, 'Web counter 2', 'WEB2', Counter::KIND_WEB);
        $other = $companies->create($this->owner, ['name' => 'Indore Traders', 'gstin' => bvGstin('23AAACI1234A1Z'), 'state_code' => '23']);
        $otherBranch = $companies->createBranch($this->owner, $other, 'Vijay Nagar', 'VJN');
        $web9 = app(CounterService::class)->create($this->owner, $otherBranch, 'Web counter 9', 'WEB9', Counter::KIND_WEB);
        app(SettingsService::class)->set($this->owner, 'business.address', $branch, '12 MG Road, Lashkar, Gwalior');
        $shirt = bvItem($this->owner, 'Shirt L', 'pcs', 'gst_5', 79_900, 38_000, '6109');
        $dal = bvItem($this->owner, 'Toor dal', 'kg', 'exempt', 14_000, 11_000, '0713');

        foreach ([$branch, $otherBranch] as $at) {
            app(OpeningStock::class)->post($this->owner, $at, (string) Str::uuid7(), [
                ['variant_id' => bvVariant($shirt), 'quantity' => '100', 'pack_id' => null, 'rate' => '380'],
                ['variant_id' => bvVariant($dal), 'quantity' => '100', 'pack_id' => null, 'rate' => '110'],
            ]);
        }

        giveRole($this->manager, 'manager', $branch);
        giveRole($this->accountant, 'accountant', $company);
        bvRoleAt($this->counterManager, Role::query()->where('system_key', 'manager')->sole(), $web2);
        bvRoleAt($this->cashier, Role::query()->where('system_key', 'cashier')->sole(), $web);
        giveRole($this->viewer, app(RoleService::class)->create($this->owner, 'Bills viewer', 3, Role::SCOPE_BRANCH, ['sales.view'], roleLimits()), $branch);
        $traders = app(PartyService::class)->create($this->owner, [
            'name' => 'QA Traders',
            'is_customer' => true,
            'is_supplier' => false,
            'registration_type' => 'regular',
            'gstin' => bvGstin('23AAAPQ1234C1Z'),
            'phone' => '98123 45621',
            'credit_limit_paise' => 50_000,
        ]);

        return compact('company', 'branch', 'web', 'web2', 'other', 'otherBranch', 'web9', 'shirt', 'dal', 'traders');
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

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', BILLS_HSN_CODES)->delete();
});

function bvGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function bvItem(User $admin, string $name, string $unit, string $rate, int $sale, int $cost, ?string $hsn): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => $hsn,
        'tax_rate_id' => TaxRate::query()->where('system_key', $rate)->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => $cost]);
}

function bvVariant(Item $item): string
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id;
}

/** A role at one counter only, as an Admin would give it. */
function bvRoleAt(User $user, Role $role, Counter $counter): void
{
    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
    MembershipRole::query()->create([
        'membership_id' => $membership->id,
        'role_id' => $role->id,
        'branch_id' => $counter->branch_id,
        'counter_id' => $counter->id,
    ]);
    app(TenantAccess::class)->forget();
}

/**
 * A bill at the web counter as the owner.
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 * @param  list<Payment>|null  $payments  all cash when null
 */
function bvSell(object $test, array $lines, ?array $payments = null, ?Party $party = null, ?Counter $counter = null): SalesInvoice
{
    return $test->context->run($test->tenant, function () use ($test, $lines, $payments, $party, $counter): SalesInvoice {
        $request = new InvoiceRequest(
            (string) Str::uuid7(),
            $counter ?? $test->web,
            CarbonImmutable::now('Asia/Kolkata')->toDateString(),
            array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(bvVariant($line[0]), $line[1], null, null), $lines),
            10_000,
            $party?->id,
            null,
        );
        $total = DB::transaction(fn (): int => app(InvoiceBuilder::class)->build($request)->tax->totalPaise);

        return app(WebCounterSales::class)->save($test->owner, $request, $payments ?? [new Payment('cash', $total)])->load('lines');
    });
}

/**
 * A bill saved and posted as a counter's device bill would be: never
 * refused, so it may take a customer over their limit (ADR 0040).
 *
 * @param  list<array{0: Item, 1: string}>  $lines
 * @param  Closure(int): list<Payment>  $payments
 * @param  string|null  $date  the document date; today when null
 */
function bvPosted(object $test, array $lines, Closure $payments, ?Party $party, string $number, ?string $date = null): SalesInvoice
{
    return $test->context->run($test->tenant, fn (): SalesInvoice => DB::transaction(function () use ($test, $lines, $payments, $party, $number, $date): SalesInvoice {
        $draft = app(InvoiceBuilder::class)->build(new InvoiceRequest(
            (string) Str::uuid7(),
            $test->web,
            $date ?? CarbonImmutable::now('Asia/Kolkata')->toDateString(),
            array_map(fn (array $line): InvoiceRequestLine => new InvoiceRequestLine(bvVariant($line[0]), $line[1], null, null), $lines),
            10_000,
            $party?->id,
            null,
        ));
        $invoice = app(InvoiceStore::class)->insert($draft, $number, $test->owner, null, CarbonImmutable::now(), $payments($draft->tax->totalPaise));
        app(PostingService::class)->postSale($invoice, $test->owner, null);

        return $invoice->load('lines');
    }));
}

/** Takes $invoice's first line back as the owner, refunded by $mode. */
function bvReturn(object $test, SalesInvoice $invoice, string $mode, int $amountPaise): SalesCreditNote
{
    $test->actingAs($test->owner)->postJson(route('counter.returns.store'), [
        'counter_id' => $invoice->counter_id,
        'seq' => 1,
        'invoice_id' => $invoice->id,
        'lines' => [['invoice_line_id' => $invoice->lines->sortBy('line_no')->first()?->id, 'quantity' => '1']],
        'id' => $id = (string) Str::uuid7(),
        'refunds' => [['mode' => $mode, 'amount_paise' => $amountPaise]],
    ])->assertOk();

    return $test->context->run($test->tenant, fn (): SalesCreditNote => SalesCreditNote::query()->findOrFail($id));
}

/** How many statements $callback sends to the database. */
function bvQueries(Closure $callback): int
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

it('lists a branch’s bills, newest first, with their kind, payments, badges, count and total', function () {
    $shirt = bvSell($this, [[$this->shirt, '1']]);
    $dal = bvSell($this, [[$this->dal, '1']], [new Payment('upi', 14_000)]);
    $mixed = bvSell($this, [[$this->dal, '1'], [$this->shirt, '1']], [new Payment('cash', 43_900), new Payment('upi', 50_000)]);
    bvSell($this, [[$this->shirt, '1']], counter: $this->web9);
    bvReturn($this, $shirt, 'cash', 79_900);

    expect([$shirt->number, $dal->number, $mixed->number])->toBe(['WEB1/2627/00001', 'WEB1/B2627/0001', 'WEB1/2627/00002']);

    $this->actingAs($this->manager)->get(route('bills.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('bills/index')
            ->where('branches', [['id' => $this->branch->id, 'name' => 'Lashkar']])
            ->where('list.filters.from', '2026-12-23')
            ->where('list.filters.to', '2026-12-23')
            ->where('list.count', 3)
            ->where('list.total_paise', 79_900 + 14_000 + 93_900)
            ->has('list.rows', 3)
            ->where('list.rows.0.number', 'WEB1/2627/00002')
            ->where('list.rows.0.kind', 'invoice_cum_bill_of_supply')
            ->where('list.rows.0.modes', ['cash', 'upi'])
            ->where('list.rows.1.number', 'WEB1/B2627/0001')
            ->where('list.rows.1.kind', 'bill_of_supply')
            ->where('list.rows.2.number', 'WEB1/2627/00001')
            ->where('list.rows.2.kind', 'tax_invoice')
            ->where('list.rows.2.returned', 'full')
            ->where('list.rows.2.exchange', false));

    $this->actingAs($this->viewer)->get(route('bills.index'))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 3)->where('list.see_cost', false));
});

it('shows bills only where the user may see them, by branch or counter', function () {
    $atOne = bvSell($this, [[$this->shirt, '1']]);
    $atTwo = bvSell($this, [[$this->shirt, '1']], counter: $this->web2);
    $elsewhere = bvSell($this, [[$this->shirt, '1']], counter: $this->web9);

    // A Cashier holds no sales.view.
    $this->actingAs($this->cashier)->get(route('bills.index'))->assertForbidden();
    $this->actingAs($this->cashier)->get(route('bills.invoice', $atOne->id))->assertForbidden();

    // A Manager at the branch sees both its counters, and not another branch's.
    $this->actingAs($this->manager)->get(route('bills.index'))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 2)->has('list.counters', 2));
    $this->actingAs($this->manager)->get(route('bills.index', ['branch' => $this->otherBranch->id]))->assertNotFound();
    $this->actingAs($this->manager)->get(route('bills.invoice', $elsewhere->id))->assertForbidden();

    // A Manager at WEB2 only sees WEB2's bills.
    $this->actingAs($this->counterManager)->get(route('bills.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.count', 1)
            ->where('list.rows.0.id', $atTwo->id)
            ->where('list.counters', [['id' => $this->web2->id, 'name' => 'Web counter 2']]));
    $this->actingAs($this->counterManager)->get(route('bills.index', ['counter' => $this->web->id]))->assertNotFound();
    $this->actingAs($this->counterManager)->get(route('bills.invoice', $atOne->id))->assertForbidden();
    $this->actingAs($this->counterManager)->get(route('bills.invoice', $atTwo->id))->assertOk();

    // The Accountant, for the whole company.
    $this->actingAs($this->accountant)->get(route('bills.index'))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 2));
});

it('filters by counter, kind, payment, customer and review flag', function () {
    $cash = bvSell($this, [[$this->shirt, '1']]);
    $upi = bvSell($this, [[$this->dal, '1']], [new Payment('upi', 14_000)]);
    $mixed = bvSell($this, [[$this->shirt, '1'], [$this->dal, '1']]);
    // ₹799 on credit, ₹500 allowed: over the credit limit.
    $credit = bvPosted($this, [[$this->shirt, '1']], fn (int $total): array => [new Payment('credit', $total)], $this->traders, 'DEV1/2627/00001');
    $two = bvSell($this, [[$this->shirt, '1']], counter: $this->web2);
    $ids = fn (array $query): array => collect($this->actingAs($this->owner)->get(route('bills.index', $query))->assertOk()
        ->viewData('page')['props']['list']['rows'])->pluck('id')->sort()->values()->all();
    $sorted = fn (SalesInvoice ...$bills): array => collect($bills)->pluck('id')->sort()->values()->all();

    expect($ids(['counter' => $this->web2->id]))->toBe($sorted($two))
        ->and($ids(['kind' => 'tax_invoice']))->toBe($sorted($cash, $credit, $two))
        ->and($ids(['kind' => 'bill_of_supply']))->toBe($sorted($upi))
        ->and($ids(['kind' => 'invoice_cum_bill_of_supply']))->toBe($sorted($mixed))
        ->and($ids(['mode' => 'upi']))->toBe($sorted($upi))
        ->and($ids(['mode' => 'credit']))->toBe($sorted($credit))
        ->and($ids(['customer' => $this->traders->id]))->toBe($sorted($credit))
        ->and($ids(['flag' => 'over_credit_limit']))->toBe($sorted($credit))
        ->and($ids(['flag' => 'any']))->toBe($sorted($credit))
        ->and($ids(['flag' => 'reported_late']))->toBe([])
        ->and($ids(['from' => '2026-12-22', 'to' => '2026-12-22']))->toBe([]);

    $this->actingAs($this->owner)->get(route('bills.index', ['customer' => $this->traders->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.customer', ['id' => $this->traders->id, 'name' => 'QA Traders', 'gstin' => $this->traders->gstin])
            ->where('list.rows.0.flags', [['flag' => 'over_credit_limit', 'corrected_on' => null]]));

    // A filter the bills list doesn't know is left out and shown under its
    // field, never ignored silently; the others still apply.
    $this->actingAs($this->owner)->get(route('bills.index', ['kind' => 'gst_reduced', 'flag' => 'itc_reversal_pending', 'mode' => 'upi', 'after' => str_repeat('x', 81)]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.refused', ['kind' => 'Choose the kind from the list.', 'flag' => 'Choose the review from the list.'])
            ->where('list.filters.kind', null)
            ->where('list.filters.flag', null)
            ->where('list.filters.mode', 'upi')
            ->where('list.count', 1)
            ->where('list.rows.0.id', $upi->id));
    $this->get(route('bills.index'))->assertInertia(fn (Assert $page) => $page->where('list.refused', []));
    $this->get(route('bills.index', ['branch' => 'not-a-branch']))->assertNotFound();
});

it('works a bill’s kind out of its lines as tests/Fixtures/document-kind.json does, in SQL', function () {
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/document-kind.json')), true);
    $items = ['taxable' => $this->shirt, 'exempt' => $this->dal];
    $made = [];

    foreach ($fixture['cases'] as $case) {
        // The kinds the shop sells: taxable and exempt stand for the rest.
        $kinds = array_map(fn (string $kind): string => $kind === 'taxable' ? 'taxable' : 'exempt', $case['kinds']);
        $bill = bvSell($this, array_map(fn (string $kind): array => [$items[$kind], '1'], $kinds));
        $made[$bill->id] = $case['kind'];
    }

    foreach (BillList::INVOICE_KINDS as $kind) {
        $listed = collect($this->actingAs($this->owner)->get(route('bills.index', ['kind' => $kind]))
            ->viewData('page')['props']['list']['rows']);

        expect($listed->pluck('id')->sort()->values()->all())
            ->toBe(collect($made)->filter(fn (string $expected): bool => $expected === $kind)->keys()->sort()->values()->all())
            ->and($listed->pluck('kind')->unique()->values()->all())->toBe($listed->isEmpty() ? [] : [$kind]);
    }
});

it('pages 50 at a time on date and ID, ties included, in the same number of queries for 1 bill or 51', function () {
    bvSell($this, [[$this->dal, '1']]);
    $this->actingAs($this->owner);
    // The session's first request settles its tenant: not counted.
    $this->get(route('bills.index'))->assertOk();
    $one = bvQueries(fn () => $this->get(route('bills.index'))->assertOk());

    foreach (range(1, 50) as $ignored) {
        bvSell($this, [[$this->dal, '1']]);
    }

    $page = null;
    $many = bvQueries(function () use (&$page): void {
        $page = $this->get(route('bills.index'))->assertOk()->viewData('page')['props']['list'];
    });

    expect($many)->toBe($one)
        ->and($page['rows'])->toHaveCount(50)
        ->and($page['count'])->toBe(51)
        ->and($page['total_paise'])->toBe(51 * 14_000)
        ->and($page['next'])->not->toBeNull();

    $second = $this->get(route('bills.index', ['after' => $page['next']]))->assertOk()->viewData('page')['props']['list'];

    $all = $this->context->run($this->tenant, fn (): array => SalesInvoice::query()->pluck('id')->all());

    expect($second['rows'])->toHaveCount(1)
        ->and([...array_column($page['rows'], 'id'), ...array_column($second['rows'], 'id')])->toEqualCanonicalizing($all)
        ->and($second['next'])->toBeNull()
        ->and($second['first'])->toBeFalse()
        ->and(array_intersect(array_column($page['rows'], 'id'), array_column($second['rows'], 'id')))->toBe([]);
});

it('filters by shift, from its day, and lists the shift’s bills only', function () {
    $before = bvSell($this, [[$this->dal, '1']]);
    $shift = $this->context->run($this->tenant, fn () => app(CounterShifts::class)->open($this->owner, $this->web, (string) Str::uuid7(), 200_000));
    $during = bvSell($this, [[$this->dal, '1']]);

    expect($during->shift_id)->toBe($shift->id)
        ->and($before->shift_id)->toBeNull();

    $this->actingAs($this->manager)->get(route('bills.index', ['shift' => $shift->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.filters.shift', $shift->id)
            ->where('list.filters.from', '2026-12-23')
            ->where('list.count', 1)
            ->where('list.rows.0.id', $during->id)
            ->where('list.shifts.0.id', $shift->id));

    $this->actingAs($this->counterManager)->get(route('bills.index', ['shift' => $shift->id]))->assertNotFound();
});

it('lists credit notes with the bill each was against, an exchange’s new bill, and the ITC flag', function () {
    $walkIn = bvSell($this, [[$this->shirt, '1']]);
    // Over QA Traders' ₹500 limit, which only a device's bill may go (ADR 0040).
    $b2b = bvPosted($this, [[$this->shirt, '1']], fn (int $total): array => [new Payment('credit', $total)], $this->traders, 'DEV1/2627/00001');
    $exchanged = bvSell($this, [[$this->shirt, '1']]);
    $refund = bvReturn($this, $walkIn, 'cash', 79_900);
    $itc = bvReturn($this, $b2b, 'credit', 79_900);

    $this->actingAs($this->owner)->postJson(route('counter.returns.exchange'), [
        'counter_id' => $this->web->id,
        'id' => $noteId = (string) Str::uuid7(),
        'bill_id' => $billId = (string) Str::uuid7(),
        'invoice_id' => $exchanged->id,
        'lines' => [['invoice_line_id' => $exchanged->lines->first()?->id, 'quantity' => '1']],
        'sale' => [
            'lines' => [['variant_id' => $this->context->run($this->tenant, fn (): string => bvVariant($this->dal)), 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null]],
            'bill_discount_basis_points' => null,
            'bill_discount_paise' => null,
            'party_id' => null,
            'buyer' => null,
        ],
        'refunds' => [['mode' => 'cash', 'amount_paise' => 65_900]],
        'payments' => [],
    ])->assertOk();

    $this->actingAs($this->accountant)->get(route('bills.credit-notes'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('bills/credit-notes')
            ->where('list.count', 3)
            ->where('list.rows.0.id', $noteId)
            ->where('list.rows.0.settled_bill.id', $billId)
            ->where('list.rows.0.modes', fn ($modes): bool => collect($modes)->sort()->values()->all() === ['cash', 'exchange'])
            ->where('list.rows.1.id', $itc->id)
            ->where('list.rows.1.kind', 'gst_reduced')
            ->where('list.rows.1.flags', [['flag' => 'itc_reversal_pending', 'corrected_on' => null]])
            ->where('list.rows.1.invoice', ['id' => $b2b->id, 'number' => $b2b->number])
            ->where('list.rows.2.id', $refund->id)
            ->where('list.rows.2.settled_bill', null));

    $this->get(route('bills.credit-notes', ['flag' => 'itc_reversal_pending']))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 1)->where('list.rows.0.id', $itc->id));
    $this->get(route('bills.credit-notes', ['mode' => 'exchange']))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 1)->where('list.rows.0.id', $noteId));

    // The exchange's new bill carries its badge, and names its note.
    $this->get(route('bills.index', ['mode' => 'exchange']))
        ->assertInertia(fn (Assert $page) => $page->where('list.rows.0.id', $billId)->where('list.rows.0.exchange', true));
    $this->get(route('bills.invoice', $billId))
        ->assertInertia(fn (Assert $page) => $page
            ->where('document.exchange_notes', [['id' => $noteId, 'number' => 'WEB1/R2627/0003']])
            ->where('document.payments.0.credit_note_number', 'WEB1/R2627/0003'));
    $this->get(route('bills.credit-note', $noteId))
        ->assertInertia(fn (Assert $page) => $page
            ->component('bills/credit-note')
            ->where('document.invoice_id', $exchanged->id)
            ->where('document.settled_bill', ['id' => $billId, 'number' => 'WEB1/B2627/0001'])
            ->where('document.copies', ['copy']));
});

it('shows a bill with its shop details as issued, its voucher, shift, returns and copies', function () {
    $bill = bvSell($this, [[$this->shirt, '1']]);
    $note = bvReturn($this, $bill, 'cash', 79_900);

    expect($bill->shop_name)->toBe('Gwalior Stores')
        ->and($bill->shop_address)->toBe('12 MG Road, Lashkar, Gwalior')
        ->and($note->shop_address)->toBe('12 MG Road, Lashkar, Gwalior');

    // A later change of address doesn't change what the bill was issued with.
    $this->context->run($this->tenant, fn () => app(SettingsService::class)->set($this->owner, 'business.address', $this->branch, '1 New Road, Gwalior'));

    $voucher = $this->context->run($this->tenant, fn (): Voucher => Voucher::query()->where('source_id', $bill->id)->sole());

    $this->actingAs($this->manager)->get(route('bills.invoice', $bill->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('bills/invoice')
            ->where('document.number', 'WEB1/2627/00001')
            ->where('document.kind', 'tax_invoice')
            // Saved at /counter since the marking shipped: it printed the original.
            ->where('document.printed_original', true)
            ->where('document.header.address', '12 MG Road, Lashkar, Gwalior')
            ->where('document.header.as_of_today', false)
            ->where('document.issued_by', $this->owner->name)
            ->where('document.counter', ['id' => $this->web->id, 'name' => 'Web counter 1'])
            ->where('document.voucher.id', $voucher->id)
            // A Manager doesn't read the books: the voucher isn't linked.
            ->where('document.voucher.link', false)
            ->where('document.credit_notes.0.id', $note->id)
            ->where('document.copies', ['duplicate_transporter', 'triplicate_supplier', 'copy'])
            ->where('document.printed', ['count' => 0, 'last' => null])
            ->where('document.may_reprint', true)
            ->missing('document.bill.lines.0.cost_paise'));

    $this->actingAs($this->accountant)->get(route('bills.invoice', $bill->id))
        ->assertInertia(fn (Assert $page) => $page->where('document.voucher.link', true));

    // A document saved before S8 kept no details: today's, said to be.
    $shown = $this->context->run($this->tenant, function () use ($bill): array {
        $older = SalesInvoice::query()->findOrFail($bill->id);
        $older->shop_name = null;

        return app(ShopDetails::class)->of($older, $this->company, Branch::query()->findOrFail($this->branch->id));
    });
    expect($shown['address'])->toBe('1 New Road, Gwalior')
        ->and($shown['as_of_today'])->toBeTrue();

    // Nor was it printed with the marking; a bill of supply never is.
    $supply = bvSell($this, [[$this->dal, '1']]);
    $this->context->run($this->tenant, function () use ($bill, $supply): void {
        $older = SalesInvoice::query()->findOrFail($bill->id);
        expect(BillView::printedOriginal($older, $this->web, DocumentKind::TAX_INVOICE))->toBeTrue();
        $older->shop_name = null;
        expect(BillView::printedOriginal($older, $this->web, DocumentKind::TAX_INVOICE))->toBeFalse()
            ->and(BillView::printedOriginal($supply, $this->web, DocumentKind::BILL_OF_SUPPLY))->toBeFalse();
    });
    $this->actingAs($this->manager)->get(route('bills.invoice', $supply->id))
        ->assertInertia(fn (Assert $page) => $page->where('document.kind', 'bill_of_supply')->where('document.printed_original', false));
});

it('labels a credit note with nothing taxable on it as having no GST to reduce', function () {
    // Exempt dal back from an invoice-cum-bill of supply: a note that may
    // reduce GST, with none on it (R2627/0006 on staging).
    $mixed = bvSell($this, [[$this->dal, '1'], [$this->shirt, '1']]);
    $taxed = bvSell($this, [[$this->shirt, '1']]);
    $dal = bvReturn($this, $mixed, 'cash', 14_000);
    $shirt = bvReturn($this, $taxed, 'cash', 79_900);

    expect($dal->gst_reduced)->toBeTrue()
        ->and($dal->taxable_paise)->toBe(0)
        ->and(BillList::noteKind(true, false, 0))->toBe('no_gst')
        ->and(BillList::noteKind(false, true, 0))->toBe('no_gst')
        ->and(BillList::noteKind(false, false, 0))->toBe('bill_of_supply')
        ->and(BillList::noteKind(true, false, 1))->toBe('gst_reduced')
        ->and(BillList::noteKind(false, true, 1))->toBe('after_cutoff');

    $this->actingAs($this->accountant)->get(route('bills.credit-notes'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.rows.0.id', $shirt->id)
            ->where('list.rows.0.kind', 'gst_reduced')
            ->where('list.rows.1.id', $dal->id)
            ->where('list.rows.1.kind', 'no_gst'));
    $this->get(route('bills.credit-notes', ['kind' => 'no_gst']))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 1)->where('list.rows.0.id', $dal->id));
    $this->get(route('bills.credit-notes', ['kind' => 'gst_reduced']))
        ->assertInertia(fn (Assert $page) => $page->where('list.count', 1)->where('list.rows.0.id', $shirt->id));
    $this->get(route('bills.credit-note', $dal->id))
        ->assertInertia(fn (Assert $page) => $page->where('document.kind', 'no_gst'));
    $this->get(route('bills.credit-note', $shirt->id))
        ->assertInertia(fn (Assert $page) => $page->where('document.kind', 'gst_reduced'));
});

it('records each copy in the audit log before it prints, and refuses what Rule 48 doesn’t allow', function () {
    $bill = bvSell($this, [[$this->shirt, '1']]);
    $supply = bvSell($this, [[$this->dal, '1']]);
    $note = bvReturn($this, $bill, 'cash', 79_900);
    $this->actingAs($this->manager);

    $this->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'duplicate_transporter', 'paper' => 'a4'])
        ->assertOk()
        ->assertJsonPath('printed.count', 1)
        ->assertJsonPath('printed_at', CarbonImmutable::now()->toIso8601String());
    $this->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'copy', 'paper' => '58mm'])
        ->assertOk()
        ->assertJsonPath('printed.count', 2);

    // The duplicate travels with the goods: A4 or A5 only. No original, ever.
    $this->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'duplicate_transporter', 'paper' => '80mm'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ['paper' => 'Print the duplicate for the transporter on A4 or A5.']]);
    $this->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'original', 'paper' => 'a4'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ['copy' => 'Choose which copy to print.']]);
    $this->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'copy', 'paper' => 'a3'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ['paper' => 'Choose the paper to print on.']]);
    // A bill of supply and a credit note: a copy only.
    $this->postJson(route('bills.invoice-copies', $supply->id), ['copy' => 'triplicate_supplier', 'paper' => 'a4'])->assertStatus(422);
    $this->postJson(route('bills.credit-note-copies', $note->id), ['copy' => 'duplicate_transporter', 'paper' => 'a4'])->assertStatus(422);
    $this->postJson(route('bills.credit-note-copies', $note->id), ['copy' => 'copy', 'paper' => 'a5'])->assertOk();

    $entries = $this->context->run($this->tenant, fn () => DB::table('audit_log')
        ->whereIn('action', ['sales_invoice.copy_printed', 'sales_credit_note.copy_printed'])
        ->orderBy('occurred_at')->orderBy('id')->get(['action', 'subject_id', 'new_values']));

    $logged = $entries->map(fn (object $entry): array => [$entry->action, $entry->subject_id, json_decode((string) $entry->new_values, true)])
        ->sortBy(fn (array $entry): string => json_encode($entry, JSON_THROW_ON_ERROR))->values()->all();

    expect($logged)->toEqualCanonicalizing([
        ['sales_invoice.copy_printed', $bill->id, ['number' => 'WEB1/2627/00001', 'copy' => 'duplicate_transporter', 'paper' => 'a4']],
        ['sales_invoice.copy_printed', $bill->id, ['number' => 'WEB1/2627/00001', 'copy' => 'copy', 'paper' => '58mm']],
        ['sales_credit_note.copy_printed', $note->id, ['number' => $note->number, 'copy' => 'copy', 'paper' => 'a5']],
    ]);

    $this->get(route('bills.invoice', $bill->id))
        ->assertInertia(fn (Assert $page) => $page->where('document.printed.count', 2));

    // Seeing isn't printing: a Cashier can't, and support never does.
    $this->actingAs($this->cashier)->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'copy', 'paper' => 'a4'])->assertForbidden();
    $this->actingAs($this->viewer)->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'copy', 'paper' => 'a4'])->assertForbidden();
    $this->actingAs($this->viewer)->get(route('bills.invoice', $bill->id))
        ->assertInertia(fn (Assert $page) => $page->where('document.may_reprint', false));
    $this->actingAs($this->counterManager)->postJson(route('bills.invoice-copies', $bill->id), ['copy' => 'copy', 'paper' => 'a4'])->assertForbidden();

    $this->context->run($this->tenant, function () {
        $superAdmin = User::factory()->superAdmin()->create();
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        $elevation = (new SupportElevation)->forceFill(['id' => (string) Str::uuid7(), 'permissions' => ['sales.reprint']]);
        app(SupportContext::class)->start($session, [$elevation]);

        try {
            $branch = Branch::query()->findOrFail($this->branch->id);

            expect(Gate::forUser($superAdmin)->allows('sales.view', $branch))->toBeTrue()
                ->and(Gate::forUser($superAdmin)->allows('sales.reprint', $branch))->toBeFalse();
        } finally {
            app(SupportContext::class)->clear();
        }
    });
});

it('finds customers to filter by in a POST, by phone or GSTIN with =, masking the phone without parties.manage', function () {
    $this->actingAs($this->owner)->postJson(route('bills.customers'), ['q' => '98123 45621'])
        ->assertOk()
        ->assertJsonPath('customers.0.id', $this->traders->id)
        ->assertJsonPath('customers.0.name', 'QA Traders')
        ->assertJsonPath('customers.0.archived', false);
    $this->postJson(route('bills.customers'), ['q' => strtolower((string) $this->traders->gstin)])
        ->assertOk()
        ->assertJsonPath('customers.0.id', $this->traders->id);
    $this->postJson(route('bills.customers'), ['q' => '9812345'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ['q' => 'Type a 10-digit phone number or a 15-character GSTIN.']]);
    // Never by name, and never in a URL.
    $this->postJson(route('bills.customers'), ['q' => 'QA Traders'])->assertStatus(422);
    $this->get(route('bills.customers').'?q=9812345621')->assertNotFound(); // the catch-all route answers a GET to a POST-only path

    $shown = $this->actingAs($this->viewer)->postJson(route('bills.customers'), ['q' => '9812345621'])->assertOk()->json('customers.0.phone');
    expect($shown)->not->toContain('45621');
});

it('links a sale’s voucher and its notices to the bill, for those who may see it', function () {
    $bill = bvPosted($this, [[$this->shirt, '1']], fn (int $total): array => [new Payment('credit', $total)], $this->traders, 'DEV1/2627/00001');
    $voucher = $this->context->run($this->tenant, fn (): Voucher => Voucher::query()->where('source_id', $bill->id)->sole());

    $this->actingAs($this->accountant)->get(route('vouchers.show', $voucher->id))
        ->assertInertia(fn (Assert $page) => $page->where('voucher.document', ['kind' => 'invoice', 'id' => $bill->id, 'number' => $bill->number]));

    $notice = $this->context->run($this->tenant, fn (): Notice => Notice::query()->where('kind', Notices::SALES_OVER_CREDIT_LIMIT)->firstOrFail());
    expect($notice->data['invoice_id'])->toBe($bill->id);

    $this->actingAs($this->manager)->get(route('notices.index'))
        ->assertInertia(fn (Assert $page) => $page->where('may_view_bills', true));
});

it('flags a bill posted after the books were locked as reported late, and lists it under review', function () {
    // The books begin with the opening stock, today: lock today from tomorrow, then post a bill dated today.
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Kolkata'));
    $this->context->run($this->tenant, fn () => app(FinancialYears::class)->lock($this->owner, $this->company->fresh(), '2026-12-23'));
    $late = bvPosted($this, [[$this->dal, '1']], fn (int $total): array => [new Payment('cash', $total)], null, 'DEV1/2627/00002', '2026-12-23');
    $voucher = $this->context->run($this->tenant, fn (): Voucher => Voucher::query()->where('source_id', $late->id)->sole());

    expect($voucher->reported_late)->toBeTrue();

    $this->actingAs($this->accountant)->get(route('bills.index', ['flag' => 'reported_late', 'from' => '2026-12-23']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('list.count', 1)
            ->where('list.rows.0.id', $late->id)
            ->where('list.rows.0.flags', [['flag' => 'reported_late', 'corrected_on' => null]]));

    $notice = $this->context->run($this->tenant, fn (): Notice => Notice::query()->where('kind', Notices::SALES_REPORTED_LATE)->firstOrFail());
    expect($notice->data['invoice_id'])->toBe($late->id);
});
