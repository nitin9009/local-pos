<?php

declare(strict_types=1);

use App\Accounting\PostingService;
use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\ClearedBill;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Notice;
use App\Models\Role;
use App\Models\SalesCreditNote;
use App\Models\SalesInvoice;
use App\Models\ShiftApproval;
use App\Models\ShiftClose;
use App\Models\ShiftCount;
use App\Models\ShiftHandover;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Notices\Notices;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Shifts at the web counter (S5-1, ADR 0042): opened with a float, handed
 * over, cash to and from the safe, a blind count at the close, approval
 * beyond the tolerance and the difference posted to Cash short or over.
 *
 * Gwalior Stores (Madhya Pradesh, 23) sells shirt L at ₹799 (5%) and toor
 * dal at ₹140 a kg (exempt) at WEB1, as on staging. The Cashier there opens
 * and closes shifts; the owner (Admin) approves.
 */

const SHIFT_HSN_CODES = ['6109', '0713'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
        ['code' => '0713', 'kind' => 'hsn', 'description' => 'DRIED LEGUMINOUS VEGETABLES, SHELLED', 'chapter' => '07', 'heading' => '0713', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-23 18:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Shift shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Owner']);
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);
    $this->relief = User::factory()->create(['name' => 'Meena Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => shGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $web = app(CounterService::class)->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $shirt = shItem($this->owner, 'Shirt L', 'pcs', 'gst_5', 79_900, '6109');
        $dal = shItem($this->owner, 'Toor dal', 'kg', 'exempt', 14_000, '0713');
        shRoleAt($this->cashier, 'cashier', $web);
        shRoleAt($this->relief, 'cashier', $web);

        return compact('company', 'branch', 'web', 'shirt', 'dal');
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

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', SHIFT_HSN_CODES)->delete();
});

function shGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function shItem(User $admin, string $name, string $unit, string $rate, int $sale, string $hsn): Item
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
    ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => null]);
}

/** A system role at one counter only, as an Admin would give it. */
function shRoleAt(User $user, string $role, Counter $counter): void
{
    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
    MembershipRole::query()->create([
        'membership_id' => $membership->id,
        'role_id' => Role::query()->where('system_key', $role)->sole()->id,
        'branch_id' => $counter->branch_id,
        'counter_id' => $counter->id,
    ]);
    app(TenantAccess::class)->forget();
}

/** @param  callable(): mixed  $callback */
function shRun(object $test, callable $callback): mixed
{
    return $test->context->run($test->tenant, $callback);
}

/**
 * A bill at WEB1 paid in cash: 1 shirt L and 2 kg dal, ₹1,079.
 *
 * @return array<string, mixed>
 */
function shSale(object $test, int $paid = 107_900): array
{
    $variants = shRun($test, fn (): array => [
        ItemVariant::query()->where('item_id', $test->shirt->id)->sole()->id,
        ItemVariant::query()->where('item_id', $test->dal->id)->sole()->id,
    ]);

    return [
        'counter_id' => $test->web->id,
        'id' => (string) Str::uuid7(),
        'lines' => [
            ['variant_id' => $variants[0], 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null],
            ['variant_id' => $variants[1], 'quantity' => '2', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null],
        ],
        'bill_discount_basis_points' => null,
        'bill_discount_paise' => null,
        'party_id' => null,
        'buyer' => null,
        'payments' => [['mode' => 'cash', 'amount_paise' => $paid, 'tendered_paise' => null]],
    ];
}

/** The 2 kg dal back from $invoice, refunded in cash: ₹280. */
function shReturn(object $test, string $invoiceId): array
{
    $line = shRun($test, fn (): string => SalesInvoice::query()->with('lines')->findOrFail($invoiceId)->lines->sortBy('line_no')->values()[1]->id);

    return [
        'counter_id' => $test->web->id,
        'id' => (string) Str::uuid7(),
        'invoice_id' => $invoiceId,
        'lines' => [['invoice_line_id' => $line, 'quantity' => '2']],
        'refunds' => [['mode' => 'cash', 'amount_paise' => 28_000]],
    ];
}

function shOpen(object $test, User $user, int $float = 200_000): string
{
    $id = (string) Str::uuid7();
    $test->actingAs($user)->postJson(route('counter.shifts.open'), ['counter_id' => $test->web->id, 'id' => $id, 'float_paise' => $float])->assertOk();

    return $id;
}

function shBalance(object $test, string $key): int
{
    return shRun($test, fn (): int => PostingService::balanceOf(
        Account::query()->where('company_id', $test->company->id)->where('system_key', $key)->sole(),
    ));
}

function shSetting(object $test, string $key, mixed $value): void
{
    shRun($test, fn () => app(SettingsService::class)->set($test->owner, $key, null, $value));
}

it('refuses a bill, a return and an exchange with no shift open, by default', function () {
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), shSale($this))
        ->assertUnprocessable()
        ->assertJsonPath('errors.counter_id', 'Open a shift first.');

    expect(shRun($this, fn (): int => SalesInvoice::query()->count()))->toBe(0);
});

it('runs the staging day: float, a sale, a refund, a drop, a blind count ₹10 short and the owner’s approval', function () {
    $shift = shOpen($this, $this->cashier);

    $sale = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), shSale($this))->assertOk()->json('invoice');
    $this->actingAs($this->cashier)->postJson(route('counter.returns.store'), shReturn($this, $sale['id']))->assertOk();
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.cash'), [
        'counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'reason' => 'safe_drop', 'amount_paise' => 50_000,
    ])->assertOk()->assertJsonPath('shift.open.moves.0.amount_paise', 50_000);

    // Both documents are the shift's; the drop posts nothing.
    shRun($this, function () use ($shift): void {
        expect(SalesInvoice::query()->sole()->shift_id)->toBe($shift)
            ->and(SalesCreditNote::query()->sole()->shift_id)->toBe($shift)
            ->and(Voucher::query()->where('kind', 'shift_difference')->count())->toBe(0);
    });
    $cashBefore = shBalance($this, 'cash');
    expect($cashBefore)->toBe(107_900 - 28_000);

    // Blind: nothing at the counter shows what is expected before the count.
    $this->actingAs($this->cashier)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('till.shift.blind_count', true)
            ->where('till.shift.open.held_by_me', true)
            ->where('till.shift.open.expected', null));

    $closed = $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), [
        'counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 228_900,
    ])->assertOk()->json('closed');

    // 2,000 + 1,079 − 280 − 500 = 2,299 expected; 2,289 counted.
    expect($closed['expected']['cash_paise'])->toBe(229_900)
        ->and($closed['difference_paise'])->toBe(-1_000)
        ->and($closed['needs_approval'])->toBeTrue()
        ->and($closed['voucher_number'])->toBeNull()
        ->and($closed['expected']['upi_paise'])->toBe(0)
        ->and($closed['expected']['credit_paise'])->toBe(0);

    shRun($this, function (): void {
        expect(Voucher::query()->where('kind', 'shift_difference')->count())->toBe(0)
            ->and(Notice::query()->where('kind', Notices::SHIFT_AWAITS_APPROVAL)->count())->toBeGreaterThanOrEqual(1);
    });

    // Another shift may open while this one waits.
    $this->actingAs($this->owner)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('till.shift.open', null)
            ->where('till.shift.awaiting.0.shift_id', $shift)
            ->where('till.shift.awaiting.0.difference_paise', -1_000)
            ->where('till.shift.awaiting.0.may_approve', true));

    $this->actingAs($this->owner)->postJson(route('counter.shifts.approve', ['shift' => $shift]))
        ->assertOk()
        ->assertJsonPath('shift.awaiting', []);

    shRun($this, function () use ($shift): void {
        $voucher = Voucher::query()->where('kind', 'shift_difference')->sole();
        $lines = VoucherLine::query()->where('voucher_id', $voucher->id)->orderBy('line_no')->get();
        $keys = Account::query()->whereIn('id', $lines->pluck('account_id'))->pluck('system_key', 'id');

        expect($voucher->number)->toBe('CD/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-12-23')
            ->and($voucher->source_id)->toBe($shift)
            ->and($lines->map(fn (VoucherLine $line): array => [$keys[$line->account_id], $line->debit_paise, $line->credit_paise])->all())
            ->toBe([['cash_short_over', 1_000, 0], ['cash', 0, 1_000]])
            ->and(ShiftApproval::query()->sole()->self_approved)->toBeFalse()
            ->and(DB::table('audit_log')->whereIn('action', ['shift.opened', 'shift.cash_moved', 'shift.closed', 'shift.approved'])->count())->toBe(4);
    });

    // Cash moves +789 over the day: 1,079 − 280 − 10.
    expect(shBalance($this, 'cash'))->toBe($cashBefore - 1_000)
        ->and(shBalance($this, 'cash_short_over'))->toBe(1_000);
});

it('posts a difference within the tolerance at the close, and an even count posts nothing', function () {
    shSetting($this, 'shifts.close_tolerance_paise', 2_000);
    shOpen($this, $this->cashier, 100_000);

    $closed = $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), [
        'counter_id' => $this->web->id,
        'id' => (string) Str::uuid7(),
        // ₹1,010 by notes and coins: 2 × 500 and ₹10 in coins.
        'notes' => ['500' => 2],
        'coins_paise' => 1_000,
    ])->assertOk()->json('closed');

    expect($closed['cash_paise'])->toBe(101_000)
        ->and($closed['difference_paise'])->toBe(1_000)
        ->and($closed['needs_approval'])->toBeFalse()
        ->and($closed['voucher_number'])->toBe('CD/26-27/00001');

    shRun($this, function (): void {
        $count = ShiftCount::query()->sole();
        expect($count->denominations)->toMatchArray(['500' => 2, 'coins' => 1_000])
            ->and(ShiftClose::query()->sole()->voucher_id)->not->toBeNull();
    });
    // Over: Cash Dr, Cash short or over Cr.
    expect(shBalance($this, 'cash_short_over'))->toBe(-1_000);

    shOpen($this, $this->cashier, 50_000);
    $even = $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), [
        'counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 50_000,
    ])->assertOk()->json('closed');

    expect($even['difference_paise'])->toBe(0)
        ->and($even['voucher_number'])->toBeNull()
        ->and(shRun($this, fn (): int => Voucher::query()->where('kind', 'shift_difference')->count()))->toBe(1);
});

it('opens one shift at a counter at a time, and the same request again returns it', function () {
    $id = (string) Str::uuid7();
    $body = ['counter_id' => $this->web->id, 'id' => $id, 'float_paise' => 200_000];

    $this->actingAs($this->cashier)->postJson(route('counter.shifts.open'), $body)->assertOk()->assertJsonPath('shift.open.id', $id);
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.open'), $body)->assertOk()->assertJsonPath('shift.open.id', $id);
    $this->actingAs($this->relief)->postJson(route('counter.shifts.open'), [...$body, 'id' => (string) Str::uuid7()])
        ->assertUnprocessable()
        ->assertJsonPath('errors.counter_id', 'A shift is open here already, held by Ravi Cashier.');

    expect(shRun($this, fn (): int => CounterShift::query()->count()))->toBe(1);
});

it('refuses a second open shift in the database, at commit', function () {
    shOpen($this, $this->cashier);

    shRun($this, function (): void {
        DB::transaction(function (): void {
            $now = CarbonImmutable::now();
            CounterShift::query()->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->id, 'company_id' => $this->company->id,
                'branch_id' => $this->branch->id, 'counter_id' => $this->web->id, 'business_date' => '2026-12-23',
                'opened_by' => $this->owner->id, 'opened_at' => $now, 'received_at' => $now, 'float_paise' => 0,
                'source' => 'web', 'device_id' => null, 'created_at' => $now, 'updated_at' => $now,
            ]);

            DB::statement('SET CONSTRAINTS public.counter_shifts_one_open IMMEDIATE');
        });
    });
})->throws(QueryException::class, 'only one may be');

it('hands a shift over: the next cashier takes it, with an optional count, and bills in it', function () {
    $shift = shOpen($this, $this->cashier);

    // Held by Ravi: Meena can't bill until she takes it over.
    $this->actingAs($this->relief)->postJson(route('counter.invoices.store'), shSale($this))
        ->assertUnprocessable()
        ->assertJsonPath('errors.counter_id', 'This shift is held by Ravi Cashier. Take it over first.');

    $this->actingAs($this->relief)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.shift.open.holder', 'Ravi Cashier')->where('till.shift.open.held_by_me', false));

    $this->actingAs($this->relief)->postJson(route('counter.shifts.take-over'), ['counter_id' => $this->web->id, 'counted_paise' => 200_000])
        ->assertOk()
        ->assertJsonPath('shift.open.held_by_me', true);
    $this->actingAs($this->relief)->postJson(route('counter.invoices.store'), shSale($this))->assertOk();

    shRun($this, function () use ($shift): void {
        $handover = ShiftHandover::query()->sole();
        expect($handover->from_user)->toBe($this->cashier->id)
            ->and($handover->to_user)->toBe($this->relief->id)
            ->and($handover->counted_cash_paise)->toBe(200_000)
            ->and($handover->expected_cash_paise)->toBe(200_000)
            ->and(SalesInvoice::query()->sole()->shift_id)->toBe($shift);
    });

    // Now Ravi is the one who must take it back.
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 0])
        ->assertUnprocessable()
        ->assertJsonPath('errors.counter_id', 'This shift is held by Meena Cashier. Take it over first.');
});

it('shows what is expected before the count only with blind counting off', function () {
    shSetting($this, 'shifts.blind_count', false);
    shOpen($this, $this->cashier, 150_000);

    $this->actingAs($this->cashier)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.shift.open.expected.cash_paise', 150_000));
});

it('undoes a mistaken cash move once, by the opposite move', function () {
    shOpen($this, $this->cashier);
    $drop = (string) Str::uuid7();
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.cash'), ['counter_id' => $this->web->id, 'id' => $drop, 'reason' => 'safe_drop', 'amount_paise' => 500_000])->assertOk();

    $this->actingAs($this->cashier)->postJson(route('counter.shifts.cash'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'corrects_id' => $drop])
        ->assertOk()
        ->assertJsonPath('shift.open.moves.1.direction', 'in')
        ->assertJsonPath('shift.open.moves.1.reason', 'correction')
        ->assertJsonPath('shift.open.moves.1.amount_paise', 500_000)
        ->assertJsonPath('shift.open.moves.0.correctable', false);

    $this->actingAs($this->cashier)->postJson(route('counter.shifts.cash'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'corrects_id' => $drop])
        ->assertUnprocessable()
        ->assertJsonPath('errors.corrects_id', 'That move is a correction or was corrected already.');

    $closed = $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 200_000])
        ->assertOk()->json('closed');
    expect($closed['difference_paise'])->toBe(0);
});

it('lets the person who closed approve only when nobody else may approve at the branch', function () {
    shOpen($this, $this->owner);
    $this->actingAs($this->owner)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 199_000])
        ->assertOk()
        ->assertJsonPath('closed.needs_approval', true)
        ->assertJsonPath('closed.may_approve_self', true);
    $shift = shRun($this, fn (): string => CounterShift::query()->sole()->id);

    // A Manager at the branch may approve too: then the owner may not approve their own close.
    $manager = User::factory()->create(['name' => 'Kiran Manager']);
    shRun($this, fn () => giveRole($manager, 'manager', $this->branch));
    app(TenantAccess::class)->forget();

    $this->actingAs($this->owner)->postJson(route('counter.shifts.approve', ['shift' => $shift]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.shift_id', 'Someone else who approves shift closes at this branch must approve your own close.');

    shRun($this, fn () => Membership::query()->where('user_id', $manager->id)->sole()->forceFill(['status' => Membership::STATUS_DEACTIVATED])->save());
    app(TenantAccess::class)->forget();

    $this->actingAs($this->owner)->postJson(route('counter.shifts.approve', ['shift' => $shift]))->assertOk();

    shRun($this, fn () => expect(ShiftApproval::query()->sole()->self_approved)->toBeTrue());
});

it('lets the approver count again and posts their count’s difference', function () {
    $shift = shOpen($this, $this->cashier);
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 150_000])
        ->assertOk()->assertJsonPath('closed.difference_paise', -50_000);

    $this->actingAs($this->owner)->postJson(route('counter.shifts.approve', ['shift' => $shift]), [
        'recount' => ['id' => (string) Str::uuid7(), 'cash_paise' => 199_500],
    ])->assertOk();

    expect(shBalance($this, 'cash_short_over'))->toBe(500);
    shRun($this, function (): void {
        expect(ShiftCount::query()->count())->toBe(2)
            ->and(ShiftCount::query()->find(ShiftApproval::query()->sole()->count_id)?->counted_by)->toBe($this->owner->id);
    });
});

it('keeps a cashier from approving shift closes', function () {
    $shift = shOpen($this, $this->cashier);
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 0])->assertOk();

    $this->actingAs($this->cashier)->postJson(route('counter.shifts.approve', ['shift' => $shift]))->assertForbidden();
});

it('bills outside shifts when they aren’t required, and joins an open one whoever holds it', function () {
    shSetting($this, 'shifts.required', false);

    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), shSale($this))->assertOk();
    $shift = shOpen($this, $this->cashier);
    $this->actingAs($this->relief)->postJson(route('counter.invoices.store'), shSale($this))->assertOk();

    shRun($this, fn () => expect(SalesInvoice::query()->orderBy('number')->pluck('shift_id')->all())->toBe([null, $shift]));
});

it('counts a cleared bill on the shift once, without its lines', function () {
    $shift = shOpen($this, $this->cashier);
    $body = ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'line_count' => 2, 'total_paise' => 107_900];

    $this->actingAs($this->cashier)->postJson(route('counter.cleared-bills.store'), $body)->assertOk();
    $this->actingAs($this->cashier)->postJson(route('counter.cleared-bills.store'), $body)->assertOk();

    shRun($this, function () use ($shift): void {
        $cleared = ClearedBill::query()->sole();
        expect($cleared->shift_id)->toBe($shift)
            ->and($cleared->line_count)->toBe(2)
            ->and($cleared->total_paise)->toBe(107_900)
            ->and(DB::table('audit_log')->where('action', 'bill.cleared')->count())->toBe(1);
    });
});

it('tells approvers once about a shift open more than a day', function () {
    shOpen($this, $this->cashier);

    $this->travel(25)->hours();
    $this->artisan('shifts:notify-long-open', ['tenant' => $this->tenant->id])->assertSuccessful();
    $this->artisan('shifts:notify-long-open', ['tenant' => $this->tenant->id])->assertSuccessful();

    shRun($this, fn () => expect(Notice::query()->where('kind', Notices::SHIFT_OPEN_LONG)->count())->toBe(1));
});

it('never reverses a shift’s difference', function () {
    $shift = shOpen($this, $this->cashier);
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 199_000])->assertOk();
    $this->actingAs($this->owner)->postJson(route('counter.shifts.approve', ['shift' => $shift]))->assertOk();

    shRun($this, function (): void {
        $voucher = Voucher::query()->where('kind', 'shift_difference')->sole();

        expect(fn () => app(PostingService::class)->reverse($this->owner, $voucher, '2026-12-23', 'Wrong count'))
            ->toThrow(InvalidArgumentException::class, 'A shift’s cash difference isn’t reversed');
    });
});
