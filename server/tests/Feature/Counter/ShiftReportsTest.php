<?php

declare(strict_types=1);

use App\Accounting\ChartOfAccounts;
use App\Accounting\PostingService;
use App\Authorization\TenantAccess;
use App\Business\CompanyDirectors;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Counter;
use App\Models\CounterShift;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\ShiftCashMove;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Settings\Gstin;
use App\Settings\Settings;
use App\Settings\SettingsService;
use App\Shifts\OwnerCash;
use App\Shifts\PettyExpenseAccounts;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Shifts, S5-2 (ADR 0042 amendment): pay-outs and pay-ins that post, the
 * X and Z reports, and the Shifts page.
 *
 * Gwalior Stores (Madhya Pradesh, 23) sells shirt L at ₹799 (5%) at WEB1,
 * as on staging. The owner (Admin) holds shifts in the staging day; the
 * Cashier there opens and closes shifts but pays nothing out.
 */

const SHIFT_REPORT_HSN_CODES = ['6109'];

beforeEach(function () {
    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->insertOrIgnore([
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-23 16:29', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Shift report shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Owner']);
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);
    $this->relief = User::factory()->create(['name' => 'Meena Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Gwalior Stores', 'gstin' => rpGstin('23AAACG1234A1Z'), 'state_code' => '23']);
        $branch = $companies->createBranch($this->owner, $company, 'Lashkar', 'LSK');
        $web = app(CounterService::class)->create($this->owner, $branch, 'Web counter 1', 'WEB1', Counter::KIND_WEB);
        $shirt = app(ItemService::class)->create($this->owner, [
            'name' => 'Shirt L',
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => '6109',
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 79_900, 'cost_paise' => 38_000]);
        rpRoleAt($this->cashier, 'cashier', $web);
        rpRoleAt($this->relief, 'cashier', $web);
        $stationery = Account::query()->where('company_id', $company->id)->where('system_key', 'stationery')->sole();

        return compact('company', 'branch', 'web', 'shirt', 'stationery');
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

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', SHIFT_REPORT_HSN_CODES)->delete();
});

function rpGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

/** A system role at one counter only, as an Admin would give it. */
function rpRoleAt(User $user, string $role, Counter $counter): void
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
function rpRun(object $test, callable $callback): mixed
{
    return $test->context->run($test->tenant, $callback);
}

function rpOpen(object $test, User $user, int $float = 200_000): string
{
    $id = (string) Str::uuid7();
    $test->actingAs($user)->postJson(route('counter.shifts.open'), ['counter_id' => $test->web->id, 'id' => $id, 'float_paise' => $float])->assertOk();

    return $id;
}

function rpBalance(object $test, string $key): int
{
    return rpRun($test, fn (): int => PostingService::balanceOf(
        Account::query()->where('company_id', $test->company->id)->where('system_key', $key)->sole(),
    ));
}

/** The company's petty expense accounts (a company-level setting). */
function rpChoose(object $test, array $accountIds): void
{
    rpRun($test, fn () => app(SettingsService::class)->set($test->owner, 'shifts.petty_expense_accounts', $test->company, $accountIds));
}

/** @return array<string, mixed> */
function rpPay(string $reason, int $paise, string $note = 'Printer paper', ?string $accountId = null, bool $acknowledge = false, ?string $id = null): array
{
    return ['id' => $id ?? (string) Str::uuid7(), 'reason' => $reason, 'amount_paise' => $paise, 'note' => $note, 'account_id' => $accountId, 'acknowledge' => $acknowledge];
}

/** @return list<array{0: string, 1: int, 2: int}> */
function rpLines(object $test, string $number): array
{
    return rpRun($test, function () use ($number): array {
        $voucher = Voucher::query()->where('number', $number)->sole();
        $lines = VoucherLine::query()->where('voucher_id', $voucher->id)->orderBy('line_no')->get();
        // A built-in account by its key; a director's, by its name.
        $keys = Account::query()->whereIn('id', $lines->pluck('account_id'))->get()->mapWithKeys(fn (Account $account): array => [$account->id => $account->system_key ?? $account->name]);

        return array_values($lines->map(fn (VoucherLine $line): array => [(string) $keys[$line->account_id], $line->debit_paise, $line->credit_paise])->all());
    });
}

/** Queries run by $callback on the runtime connection. */
function rpQueries(Closure $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('runs the staging day: a sale, a cleared bill, a ₹100 petty expense, the X report, an even close and the Z report', function () {
    rpChoose($this, [$this->stationery->id]);
    $shift = rpOpen($this, $this->owner);
    $variant = rpRun($this, fn (): string => ItemVariant::query()->where('item_id', $this->shirt->id)->sole()->id);

    $this->actingAs($this->owner)->postJson(route('counter.invoices.store'), [
        'counter_id' => $this->web->id,
        'id' => (string) Str::uuid7(),
        'lines' => [['variant_id' => $variant, 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null]],
        'bill_discount_basis_points' => null,
        'bill_discount_paise' => null,
        'party_id' => null,
        'buyer' => null,
        'payments' => [['mode' => 'cash', 'amount_paise' => 79_900, 'tendered_paise' => null]],
    ])->assertOk();
    $this->actingAs($this->owner)->postJson(route('counter.cleared-bills.store'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'line_count' => 1, 'total_paise' => 79_900])->assertOk();

    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 10_000, 'Printer paper', $this->stationery->id))
        ->assertOk()
        ->assertJsonPath('shift.open.moves.0.reason', 'petty_expense')
        ->assertJsonPath('shift.open.moves.0.account', 'Printing and stationery')
        ->assertJsonPath('shift.open.moves.0.voucher', 'CP/26-27/00001')
        ->assertJsonPath('shift.open.moves.0.recorded_by', null)
        ->assertJsonPath('shift.open.moves.0.correctable', true)
        ->assertJsonPath('shift.today', '2026-12-23');

    expect(rpLines($this, 'CP/26-27/00001'))->toBe([['stationery', 10_000, 0], ['cash', 0, 10_000]]);
    rpRun($this, function (): void {
        $voucher = Voucher::query()->where('number', 'CP/26-27/00001')->sole();
        expect($voucher->kind)->toBe('cash_payment')
            ->and($voucher->source_type)->toBe('shift_cash_move')
            ->and($voucher->source_id)->toBe(ShiftCashMove::query()->sole()->id)
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-23');
    });

    $x = $this->actingAs($this->owner)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk()->json('report');
    expect($x['final'])->toBeFalse()
        ->and($x['counter'])->toBe('Web counter 1')
        ->and($x['float_paise'])->toBe(200_000)
        ->and($x['bills'])->toBe(['count' => 1, 'total_paise' => 79_900, 'discount_paise' => 0])
        ->and($x['credit_notes'])->toBe(['count' => 0, 'total_paise' => 0])
        ->and($x['cleared'])->toBe(['count' => 1, 'total_paise' => 79_900, 'lines' => 1, 'most_lines' => 1])
        ->and($x['modes'][0])->toBe(['mode' => 'cash', 'taken_paise' => 79_900, 'refunded_paise' => 0])
        ->and($x['move_totals'])->toBe([['reason' => 'petty_expense', 'account' => 'Printing and stationery', 'in_paise' => 0, 'out_paise' => 10_000]])
        ->and($x['moves'][0]['note'])->toBe('Printer paper')
        ->and($x['moves'][0]['flags'])->toBe([])
        // The day in India it was recorded: the Act its flags cite (ADR 0044 D1).
        ->and($x['moves'][0]['day'])->toBe('2026-12-23')
        ->and($x['moves'][0]['held'])->toBeNull()
        ->and($x['by_directors'])->toBeFalse()
        // S7b-3b: by who billed, and who moved cash.
        ->and($x['cashiers'])->toBe([['name' => 'Asha Owner', 'bills' => 1, 'bills_paise' => 79_900, 'notes' => 0, 'notes_paise' => 0, 'cash_paise' => 79_900, 'moved_in_paise' => 0, 'moved_out_paise' => 10_000]])
        // 2,000 + 799 − 100.
        ->and($x['expected'])->toBe(['cash_paise' => 269_900, 'upi_paise' => 0, 'card_paise' => 0, 'credit_paise' => 0])
        ->and($x['count'])->toBeNull()
        ->and($x['close'])->toBeNull();

    $this->actingAs($this->owner)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 269_900])
        ->assertOk()
        ->assertJsonPath('closed.difference_paise', 0)
        ->assertJsonPath('closed.voucher_number', null);

    $z = $this->actingAs($this->owner)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk()->json('report');
    expect($z['final'])->toBeTrue()
        ->and($z['closed_by'])->toBe('Asha Owner')
        ->and($z['expected']['cash_paise'])->toBe(269_900)
        ->and($z['count'])->toMatchArray(['cash_paise' => 269_900, 'difference_paise' => 0])
        ->and($z['close'])->toMatchArray(['needs_approval' => false, 'voucher' => null])
        ->and($z['approval'])->toBeNull()
        ->and($z['after_close'])->toBe([])
        ->and($z['bills']['count'])->toBe(1);

    // Over the day: Cash +699, Printing and stationery +100.
    expect(rpBalance($this, 'cash'))->toBe(69_900)
        ->and(rpBalance($this, 'stationery'))->toBe(10_000);
});

it('builds the report in the same number of queries whatever the shift holds', function () {
    $shift = rpOpen($this, $this->owner);
    $drop = fn () => $this->actingAs($this->owner)->postJson(route('counter.shifts.cash'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'reason' => 'safe_drop', 'amount_paise' => 1_000])->assertOk();
    $report = fn () => $this->actingAs($this->owner)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk();

    $drop();
    $one = rpQueries($report);
    $drop();
    $drop();
    $three = rpQueries($report);

    expect($three)->toBe($one);
});

it('posts the owner’s drawings and cash in, counted in the drawer, numbered CP and CR', function () {
    rpOpen($this, $this->owner);
    $shift = rpRun($this, fn (): string => CounterShift::query()->sole()->id);

    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_drawings', 50_000, 'For home'))->assertOk();
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_capital', 100_000, 'Change for the day'))->assertOk();

    expect(rpLines($this, 'CP/26-27/00001'))->toBe([['drawings', 50_000, 0], ['cash', 0, 50_000]])
        ->and(rpLines($this, 'CR/26-27/00001'))->toBe([['cash', 100_000, 0], ['capital', 0, 100_000]]);

    // 2,000 − 500 + 1,000 = 2,500 expected.
    $this->actingAs($this->owner)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 250_000])
        ->assertOk()
        ->assertJsonPath('closed.difference_paise', 0);
});

it('cites the 1961 Act’s sections for a director’s cash of 2025-26 and the 2025 Act’s from 1 April 2026 (ADR 0044 D1)', function () {
    $warnings = fn (string $reason, int $paise, string $day, int $owed): array => array_column(OwnerCash::checksOn($reason, $paise, $day, 'Vikram Rao', $owed), 'warning');

    expect($warnings('owner_capital', 2_000_000, '2026-03-31', 0))->toBe(['A loan of ₹20,000 or more isn’t to be taken in cash under s.269SS of the Income-tax Act, 1961: take it by bank transfer or cheque.'])
        ->and($warnings('owner_capital', 2_000_000, '2026-04-01', 0))->toBe(['A loan of ₹20,000 or more isn’t to be taken in cash under s.185 of the Income-tax Act, 2025: take it by bank transfer or cheque.'])
        ->and($warnings('owner_drawings', 500_000, '2026-03-31', 5_000_000))->toBe([
            'The company owes Vikram Rao ₹50,000. Repaying loans or deposits of ₹20,000 or more in cash goes against s.269T of the Income-tax Act, 1961, and the penalty under s.271E of the Income-tax Act, 1961 equals the amount repaid: repay it by bank transfer or cheque.',
        ])
        ->and($warnings('owner_drawings', 500_000, '2026-04-01', 5_000_000))->toBe([
            'The company owes Vikram Rao ₹50,000. Repaying loans or deposits of ₹20,000 or more in cash goes against s.188 of the Income-tax Act, 2025, and the penalty under s.453 of the Income-tax Act, 2025 equals the amount repaid: repay it by bank transfer or cheque.',
        ])
        ->and($warnings('owner_drawings', 2_500_000, '2026-03-31', 0))->toBe([
            'This leaves Vikram Rao’s loan account in debit by ₹25,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (s.2(22)(e) of the Income-tax Act, 1961).',
        ])
        ->and($warnings('owner_drawings', 2_500_000, '2026-04-01', 0))->toBe([
            'This leaves Vikram Rao’s loan account in debit by ₹25,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (the Income-tax Act, 2025).',
        ]);
});

it('counts what the company already owes the director (S7b-3c)', function () {
    $flags = fn (string $reason, int $paise, int $owed): array => array_map(fn (array $check): int => $check['paise'], OwnerCash::checksOn($reason, $paise, '2026-12-23', 'Vikram Rao', $owed));

    // ₹5,000 in on top of ₹18,000 owed: ₹23,000 in all.
    expect(array_column(OwnerCash::checksOn('owner_capital', 500_000, '2026-12-23', 'Vikram Rao', 1_800_000), 'warning'))->toBe([
        'With the ₹18,000 the company already owes Vikram Rao, this comes to ₹23,000. A loan of ₹20,000 or more, counting what is already owed, isn’t to be taken in cash under s.185 of the Income-tax Act, 2025: take it by bank transfer or cheque.',
    ])
        ->and($flags('owner_capital', 100_000, 1_800_000))->toBe([])
        // Owed by the director, nothing counts towards the loan.
        ->and($flags('owner_capital', 1_999_900, -500_000))->toBe([])
        // ₹5,000 out against ₹50,000 owed: repaid in cash; owed nothing, only the debit.
        ->and($flags('owner_drawings', 500_000, 5_000_000))->toBe(['cash_repayment_limit' => 500_000])
        ->and($flags('owner_drawings', 2_500_000, 0))->toBe(['director_loan_debit' => 2_500_000])
        ->and($flags('owner_drawings', 2_500_000, 2_000_000))->toBe(['cash_repayment_limit' => 2_500_000, 'director_loan_debit' => 500_000])
        ->and($flags('owner_drawings', 1_000_000, 1_999_900))->toBe([]);
});

it('refuses a company’s owner’s cash at the web until it has a director, saying where to add one', function () {
    rpRun($this, fn () => app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company'));
    $shift = rpOpen($this, $this->owner);

    $this->actingAs($this->owner)->getJson(route('counter.shifts.state', ['counter_id' => $this->web->id]))
        ->assertOk()
        ->assertJsonPath('shift.pay.directors', [])
        ->assertJsonPath('shift.pay.may_add_directors', true)
        ->assertJsonPath('shift.pay.directors_url', route('companies.index').'#directors-'.$this->company->id);
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_capital', 100_000, 'Change'))
        ->assertUnprocessable()
        ->assertJsonPath('errors.director_id', 'No director is recorded for this company yet. Add one on the Companies page, under this company’s directors.');

    expect(rpRun($this, fn () => ShiftCashMove::query()->count()))->toBe(0);
});

it('posts a director’s cash to their own loan account, with the second tick for a loan taken or repaid in cash and their account left in debit', function () {
    $director = rpRun($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', '01234567');
    });
    $shift = rpOpen($this, $this->owner);
    $pay = fn (array $body) => $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), [...$body, 'director_id' => $director->id]);
    $owed = fn (): mixed => $this->actingAs($this->owner)->getJson(route('counter.shifts.state', ['counter_id' => $this->web->id]))->json('shift.pay.loan_balances_paise.'.$director->id);
    // 23 Dec 2026: the Income-tax Act, 2025 (ADR 0044 D1).
    $repaid = fn (string $owed): string => "The company owes Vikram Rao ₹{$owed}. Repaying loans or deposits of ₹20,000 or more in cash goes against s.188 of the Income-tax Act, 2025, and the penalty under s.453 of the Income-tax Act, 2025 equals the amount repaid: repay it by bank transfer or cheque.";

    $this->actingAs($this->owner)->getJson(route('counter.shifts.state', ['counter_id' => $this->web->id]))
        ->assertOk()
        ->assertJsonPath('shift.pay.by_directors', true)
        ->assertJsonPath('shift.pay.loan_warn_from_paise', 2_000_000)
        ->assertJsonPath('shift.pay.directors', [['id' => $director->id, 'name' => 'Vikram Rao']])
        ->assertJsonPath('shift.pay.loan_balances_paise.'.$director->id, 0)
        ->assertJsonPath('shift.pay.shared_loan_paise', 0)
        ->assertJsonPath('shift.pay.today', '2026-12-23');

    // Naming no director is refused.
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_capital', 100_000, 'Change'))
        ->assertUnprocessable()->assertJsonPath('errors.director_id', 'Choose the director whose loan this is.');
    // Below ₹20,000, no tick; then ₹5,000 more makes ₹24,999 taken in cash.
    $pay(rpPay('owner_capital', 1_999_900, 'Change'))->assertOk();
    $pay(rpPay('owner_capital', 500_000, 'Stock money'))->assertUnprocessable()
        ->assertJsonPath('errors.acknowledge', 'With the ₹19,999 the company already owes Vikram Rao, this comes to ₹24,999. A loan of ₹20,000 or more, counting what is already owed, isn’t to be taken in cash under s.185 of the Income-tax Act, 2025: take it by bank transfer or cheque.');
    $pay(rpPay('owner_capital', 500_000, 'Stock money', acknowledge: true))->assertOk();
    // Owed ₹24,999: even ₹500 out repays a loan of ₹20,000 or more in cash.
    $pay(rpPay('owner_drawings', 50_000, 'For home'))->assertUnprocessable()->assertJsonPath('errors.acknowledge', $repaid('24,999'));
    $pay(rpPay('owner_drawings', 50_000, 'For home', acknowledge: true))->assertOk();
    $pay(rpPay('owner_drawings', 2_000_000, 'Repaid', acknowledge: true))->assertOk();
    // Owed ₹4,499: ₹25,000 out leaves his account ₹20,501 in debit, and nothing else.
    expect($owed())->toBe(449_900);
    $pay(rpPay('owner_drawings', 2_500_000, 'Repaid in full'))->assertUnprocessable()
        ->assertJsonPath('errors.acknowledge', 'This leaves Vikram Rao’s loan account in debit by ₹20,501: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (the Income-tax Act, 2025).');
    $pay(rpPay('owner_drawings', 2_500_000, 'Repaid in full', acknowledge: true))->assertOk();

    expect(rpLines($this, 'CR/26-27/00001'))->toBe([['cash', 1_999_900, 0], ['Vikram Rao', 0, 1_999_900]])
        ->and(rpLines($this, 'CP/26-27/00003'))->toBe([['Vikram Rao', 2_500_000, 0], ['cash', 0, 2_500_000]])
        ->and($owed())->toBe(-2_050_100)
        ->and(rpBalance($this, 'directors_loan'))->toBe(0);

    rpRun($this, function () use ($director): void {
        $flags = VoucherFlag::query()->join('vouchers', 'vouchers.id', '=', 'voucher_flags.voucher_id')
            ->orderBy('vouchers.number')->orderBy('voucher_flags.flag')
            ->get(['vouchers.number', 'voucher_flags.flag', 'voucher_flags.amount_paise'])
            ->map(fn ($row): array => [$row->number, $row->flag, $row->amount_paise])->all();

        expect($flags)->toBe([
            ['CP/26-27/00001', 'cash_repayment_limit', 50_000],
            ['CP/26-27/00002', 'cash_repayment_limit', 2_000_000],
            ['CP/26-27/00003', 'director_loan_debit', 2_050_100],
            ['CR/26-27/00002', 'cash_loan_limit', 500_000],
        ])
            ->and(Voucher::query()->where('number', 'CR/26-27/00002')->sole()->narration)->toContain('Director’s loan: cash in')
            ->and(ShiftCashMove::query()->whereNotNull('director_id')->count())->toBe(5)
            ->and(ShiftCashMove::query()->value('director_id'))->toBe($director->id)
            ->and(Account::query()->findOrFail($director->account_id)->group->system_key)->toBe('directors_loans');

        $warned = DB::table('audit_log')->where('action', 'shift.cash_moved')->orderBy('seq')->pluck('new_values')
            ->map(fn (string $values): mixed => json_decode($values, true)['owner_cash_warnings'] ?? null)->all();
        expect($warned)->toBe([null, ['cash_loan_limit'], ['cash_repayment_limit'], ['cash_repayment_limit'], ['director_loan_debit']]);
    });

    $x = $this->actingAs($this->owner)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk()->json('report');
    expect($x['by_directors'])->toBeTrue()
        ->and(array_column($x['moves'], 'flags'))->toBe([[], ['cash_loan_limit'], ['cash_repayment_limit'], ['cash_repayment_limit'], ['director_loan_debit']]);

    // The voucher page lists each voucher's flags too.
    $loan = rpRun($this, fn (): string => Voucher::query()->where('number', 'CR/26-27/00002')->value('id'));
    $this->actingAs($this->owner)->get(route('vouchers.show', $loan))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('voucher.flags', ['cash_loan_limit'])
        ->where('voucher.document_date', '2026-12-23'));
});

it('adds the shared account’s balance to every director’s-loan warning until a journal splits it (D6)', function () {
    $director = rpRun($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    $shared = rpRun($this, fn (): string => Account::query()->where('company_id', $this->company->id)->where('system_key', 'directors_loan')->value('id'));
    $cash = rpRun($this, fn (): string => Account::query()->where('company_id', $this->company->id)->where('system_key', 'cash')->value('id'));
    // What S7b-3b left there: ₹1,600 Dr.
    $this->actingAs($this->owner)->from(route('journals.create'))->post(route('journals.store'), [
        'company_id' => $this->company->id,
        'entry_id' => (string) Str::uuid7(),
        'document_date' => '2026-12-01',
        'narration' => 'Left on the shared account',
        'lines' => [['account_id' => $shared, 'debit' => '1600'], ['account_id' => $cash, 'credit' => '1600']],
    ])->assertSessionHasNoErrors();
    $shift = rpOpen($this, $this->owner);

    $this->actingAs($this->owner)->getJson(route('counter.shifts.state', ['counter_id' => $this->web->id]))->assertJsonPath('shift.pay.shared_loan_paise', -160_000);
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), [...rpPay('owner_drawings', 2_500_000, 'Home'), 'director_id' => $director->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.acknowledge', 'This leaves Vikram Rao’s loan account in debit by ₹25,000: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (the Income-tax Act, 2025). The shared Directors’ loan account still holds ₹1,600 Dr not yet split by director, so this check may be too low.');

    // The Companies card says so, with the journal's link for whoever may post it.
    $this->actingAs($this->owner)->get(route('companies.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('companies.0.shared_loan_paise', -160_000)
        ->where('companies.0.can_post_journal', true)
        ->where('companies.0.directors.0.name', 'Vikram Rao'));
});

it('warns about nothing on a proprietor’s own drawings and capital, however large', function () {
    rpRun($this, fn () => app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'proprietorship'));
    $shift = rpOpen($this, $this->owner);

    $this->actingAs($this->owner)->getJson(route('counter.shifts.state', ['counter_id' => $this->web->id]))
        ->assertJsonPath('shift.pay.by_directors', false)
        ->assertJsonPath('shift.pay.directors', []);
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_capital', 5_000_000, 'Capital'))->assertOk();
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_drawings', 7_000_000, 'Home'))->assertOk();

    expect(rpLines($this, 'CP/26-27/00001'))->toBe([['drawings', 7_000_000, 0], ['cash', 0, 7_000_000]])
        ->and(rpRun($this, fn () => VoucherFlag::query()->count()))->toBe(0);
});
it('lets a Manager pay petty expenses but not record the owner’s cash, and a Cashier neither', function () {
    rpChoose($this, [$this->stationery->id]);
    $shift = rpOpen($this, $this->cashier);
    $manager = User::factory()->create(['name' => 'Kiran Manager']);
    rpRun($this, fn () => giveRole($manager, 'manager', $this->branch));
    app(TenantAccess::class)->forget();

    $this->actingAs($manager)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 5_000, 'Tea', $this->stationery->id))->assertOk();
    $this->actingAs($manager)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('owner_drawings', 5_000, 'Home'))->assertForbidden();
    $this->actingAs($this->cashier)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 5_000, 'Tea', $this->stationery->id))->assertForbidden();

    // The holder sees the move recorded on the Shifts page, and who recorded it.
    $this->actingAs($this->cashier)->getJson(route('counter.shifts.state', ['counter_id' => $this->web->id]))
        ->assertOk()
        ->assertJsonPath('shift.open.moves.0.recorded_by', 'Kiran Manager')
        ->assertJsonPath('shift.open.moves.0.amount_paise', 5_000)
        ->assertJsonPath('shift.open.moves.0.correctable', false)
        ->assertJsonPath('shift.pay.reasons', []);
});

it('refuses a petty expense with no accounts chosen, or one not chosen, and asks a second tick above ₹10,000', function () {
    $shift = rpOpen($this, $this->owner);

    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 5_000, 'Tea', $this->stationery->id))
        ->assertUnprocessable()
        ->assertJsonPath('errors.account_id', 'No petty expense accounts are chosen for this company. An Admin chooses them in Settings, under Shifts.');

    rpChoose($this, [$this->stationery->id]);
    $rent = rpRun($this, fn (): string => Account::query()->where('company_id', $this->company->id)->where('system_key', 'rent')->sole()->id);
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 5_000, 'Tea', $rent))
        ->assertUnprocessable()
        ->assertJsonPath('errors.account_id', 'Choose one of the petty expense accounts.');
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 5_000, '', $this->stationery->id))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('note');

    // A cash expense above ₹10,000: a warning, never a refusal. Its 2025 Act number is to be confirmed.
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 1_000_100, 'Shelves', $this->stationery->id))
        ->assertUnprocessable()
        ->assertJsonPath('errors.acknowledge', 'Cash payments above ₹10,000 to one person in a day aren’t allowed as a business expense under the Income-tax Act, 2025.');
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 1_000_000, 'Shelves', $this->stationery->id))->assertOk();
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 1_000_100, 'Shelves', $this->stationery->id, acknowledge: true))->assertOk();

    rpRun($this, function (): void {
        $acknowledged = DB::table('audit_log')->where('action', 'shift.cash_moved')->orderBy('seq')->pluck('new_values')
            ->map(fn (string $values): mixed => json_decode($values, true)['cash_expense_acknowledged'] ?? null)->all();

        expect($acknowledged)->toBe([null, true])
            ->and(Voucher::query()->where('kind', 'cash_payment')->count())->toBe(2);
    });
});

it('answers the same pay-out again with the move recorded once', function () {
    rpChoose($this, [$this->stationery->id]);
    $shift = rpOpen($this, $this->owner);
    $body = rpPay('petty_expense', 10_000, 'Printer paper', $this->stationery->id);

    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), $body)->assertOk();
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), $body)->assertOk();

    rpRun($this, fn () => expect(ShiftCashMove::query()->count())->toBe(1)->and(Voucher::query()->where('kind', 'cash_payment')->count())->toBe(1));
});

it('undoes a pay-out while the shift is open by reversing its voucher, and never from the vouchers page', function () {
    rpChoose($this, [$this->stationery->id]);
    $shift = rpOpen($this, $this->owner);
    $id = (string) Str::uuid7();
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), rpPay('petty_expense', 10_000, 'Printer paper', $this->stationery->id, id: $id))->assertOk();

    rpRun($this, function (): void {
        $voucher = Voucher::query()->where('kind', 'cash_payment')->sole();

        expect(fn () => app(PostingService::class)->reverse($this->owner, $voucher, '2026-12-23', 'Wrong'))
            ->toThrow(InvalidArgumentException::class, 'A pay-out or pay-in from a drawer is undone at its shift while the shift is open.');
    });

    $correction = (string) Str::uuid7();
    $this->actingAs($this->owner)->postJson(route('shifts.undo', ['shift' => $shift, 'move' => $id]), ['id' => $correction])
        ->assertOk()
        ->assertJsonPath('shift.open.moves.1.reason', 'correction')
        ->assertJsonPath('shift.open.moves.1.direction', 'in')
        ->assertJsonPath('shift.open.moves.0.correctable', false)
        // The list marks the move undone by its reversal, and links them both ways.
        ->assertJsonPath('shift.open.moves.0.undone_by', ['id' => $correction, 'voucher' => 'RV/26-27/00001'])
        ->assertJsonPath('shift.open.moves.0.corrects_id', null)
        ->assertJsonPath('shift.open.moves.1.corrects_id', $id)
        ->assertJsonPath('shift.open.moves.1.undone_by', null);

    // The voucher page links the pay-out and its reversal both ways.
    [$paid, $reversal] = rpRun($this, fn (): array => [Voucher::query()->where('kind', 'cash_payment')->sole(), Voucher::query()->where('kind', 'reversal')->sole()]);
    $this->actingAs($this->owner)->get(route('vouchers.show', $paid->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('voucher.reversal', ['id' => $reversal->id, 'number' => 'RV/26-27/00001'])
        ->where('voucher.flags', []));
    $this->actingAs($this->owner)->get(route('vouchers.show', $reversal->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('voucher.reverses', ['id' => $paid->id, 'number' => 'CP/26-27/00001'])
        ->where('voucher.narration', 'Undone at Web counter 1: Petty expense recorded by mistake'));

    expect(rpBalance($this, 'stationery'))->toBe(0)
        ->and(rpBalance($this, 'cash'))->toBe(0);
    rpRun($this, fn () => expect(Voucher::query()->where('kind', 'reversal')->sole()->reverses_voucher_id)->toBe(Voucher::query()->where('kind', 'cash_payment')->sole()->id));

    // Counted as nothing moved: the float.
    $this->actingAs($this->owner)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 200_000])
        ->assertOk()
        ->assertJsonPath('closed.difference_paise', 0);
});

it('words an undo’s reason by the move’s own label: a director’s cash names the director, an owner’s keeps the owner’s words', function () {
    $undo = function (string $shift, array $body): string {
        $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), $body)->assertOk();
        $this->actingAs($this->owner)->postJson(route('shifts.undo', ['shift' => $shift, 'move' => $body['id']]), ['id' => (string) Str::uuid7()])->assertOk();

        return rpRun($this, fn (): string => (string) Voucher::query()->where('kind', 'reversal')->orderByDesc('number')->value('narration'));
    };

    // A proprietor's drawings: the owner's words.
    rpRun($this, fn () => app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'proprietorship'));
    $shift = rpOpen($this, $this->owner);
    expect($undo($shift, rpPay('owner_drawings', 50_000, 'For home')))->toBe('Undone at Web counter 1: Owner’s drawings recorded by mistake');

    // A private company's director: the director's loan, naming them.
    $director = rpRun($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    expect($undo($shift, [...rpPay('owner_capital', 100_000, 'Change'), 'director_id' => $director->id]))
        ->toBe('Undone at Web counter 1: Director’s loan: cash in (Vikram Rao) recorded by mistake')
        ->and($undo($shift, [...rpPay('owner_drawings', 50_000, 'For home', acknowledge: true), 'director_id' => $director->id]))
        ->toBe('Undone at Web counter 1: Director’s loan: cash out (Vikram Rao) recorded by mistake');
});

it('warns before undoing a director’s cash in that leaves their account in debit, and flags the reversal', function () {
    $director = rpRun($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    $shift = rpOpen($this, $this->owner);
    $capital = [...rpPay('owner_capital', 100_000, 'Change'), 'director_id' => $director->id];
    // Owed ₹1,000, then ₹500 after the cash out: no warning for either.
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), $capital)->assertOk();
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), [...rpPay('owner_drawings', 50_000, 'For home'), 'director_id' => $director->id])->assertOk();

    // Taking back the ₹1,000 while the ₹500 out stands leaves him ₹500 in debit.
    $undo = ['id' => (string) Str::uuid7()];
    $this->actingAs($this->owner)->postJson(route('shifts.undo', ['shift' => $shift, 'move' => $capital['id']]), $undo)
        ->assertUnprocessable()
        ->assertJsonPath('errors.acknowledge', fn (string $warning): bool => str_starts_with($warning, 'This leaves Vikram Rao’s loan account in debit by ₹500: the company would be lending to a director.'));
    expect(rpRun($this, fn () => Voucher::query()->where('kind', 'reversal')->count()))->toBe(0);

    $this->actingAs($this->owner)->postJson(route('shifts.undo', ['shift' => $shift, 'move' => $capital['id']]), [...$undo, 'acknowledge' => true])->assertOk();

    rpRun($this, function () use ($undo) {
        $reversal = Voucher::query()->where('kind', 'reversal')->sole();

        expect(VoucherFlag::query()->where('voucher_id', $reversal->id)->get(['flag', 'amount_paise'])->toArray())->toBe([['flag' => 'director_loan_debit', 'amount_paise' => 50_000]])
            ->and(DB::table('audit_log')->where('action', 'shift.cash_moved')->get()->map(fn (object $row): array => json_decode((string) $row->new_values, true))->firstWhere('move_id', $undo['id']))
            ->toMatchArray(['owner_cash_warnings' => ['director_loan_debit'], 'owner_cash_acknowledged' => true]);
    });
});

it('undoes a director’s cash out without a warning: it only adds to what is owed', function () {
    $director = rpRun($this, function () {
        app(SettingsService::class)->set($this->owner, 'business.constitution', $this->company, 'private_company');

        return app(CompanyDirectors::class)->add($this->owner, $this->company, 'Vikram Rao', null);
    });
    $shift = rpOpen($this, $this->owner);
    $drawings = [...rpPay('owner_drawings', 50_000, 'For home', acknowledge: true), 'director_id' => $director->id];
    $this->actingAs($this->owner)->postJson(route('shifts.pay', ['shift' => $shift]), $drawings)->assertOk();
    $this->actingAs($this->owner)->postJson(route('shifts.undo', ['shift' => $shift, 'move' => $drawings['id']]), ['id' => (string) Str::uuid7()])->assertOk();

    expect(rpRun($this, fn () => VoucherFlag::query()->join('vouchers', 'vouchers.id', '=', 'voucher_flags.voucher_id')->where('vouchers.kind', 'reversal')->count()))->toBe(0);
});

it('shows the X report to approvers while counting is blind, and to the holder too once it isn’t', function () {
    $shift = rpOpen($this, $this->cashier);

    $this->actingAs($this->cashier)->getJson(route('shifts.report', ['shift' => $shift]))->assertForbidden();
    $this->actingAs($this->owner)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk();

    rpRun($this, fn () => app(SettingsService::class)->set($this->owner, 'shifts.blind_count', null, false));
    $this->actingAs($this->cashier)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk();
    $this->actingAs($this->relief)->getJson(route('shifts.report', ['shift' => $shift]))->assertForbidden();

    // The Z report: whoever closed it, and approvers; not another cashier.
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 200_000])->assertOk();
    $this->actingAs($this->cashier)->getJson(route('shifts.report', ['shift' => $shift]))->assertOk()->assertJsonPath('report.final', true);
    $this->actingAs($this->relief)->getJson(route('shifts.report', ['shift' => $shift]))->assertForbidden();
});

it('lists a branch’s shifts for approvers, and only their own for anyone else', function () {
    $mine = rpOpen($this, $this->cashier);
    $this->actingAs($this->cashier)->postJson(route('counter.shifts.close'), ['counter_id' => $this->web->id, 'id' => (string) Str::uuid7(), 'cash_paise' => 199_000])
        ->assertOk()
        ->assertJsonPath('closed.needs_approval', true);
    $other = rpOpen($this, $this->relief);

    $this->actingAs($this->owner)->get(route('shifts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('shifts/index')
            ->where('branch.may_approve', true)
            ->where('branch.open.0.id', $other)
            ->where('branch.open.0.counter', 'Web counter 1')
            ->where('branch.awaiting.0.shift_id', $mine)
            ->where('branch.awaiting.0.counter', 'Web counter 1')
            ->where('branch.closed.0.shift_id', $mine)
            ->where('branch.closed.0.status', 'waiting')
            ->where('branch.closed.0.difference_paise', -1_000));

    $this->actingAs($this->cashier)->get(route('shifts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('branch.may_approve', false)
            ->where('branch.open', [])
            ->where('branch.awaiting', [])
            ->where('branch.closed.0.shift_id', $mine));

    $this->actingAs($this->relief)->get(route('shifts.index'))
        ->assertInertia(fn (Assert $page) => $page->where('branch.open.0.id', $other)->where('branch.closed', []));

    // Approved there, as counted.
    $this->actingAs($this->cashier)->postJson(route('shifts.approve', ['shift' => $mine]))->assertForbidden();
    $this->actingAs($this->owner)->postJson(route('shifts.approve', ['shift' => $mine]))->assertOk();
    $this->actingAs($this->owner)->get(route('shifts.index'))
        ->assertInertia(fn (Assert $page) => $page->where('branch.awaiting', [])->where('branch.closed.0.status', 'approved')->where('branch.closed.0.voucher', 'CD/26-27/00001'));

    $z = $this->actingAs($this->owner)->getJson(route('shifts.report', ['shift' => $mine]))->json('report');
    expect($z['approval'])->toMatchArray(['by' => 'Asha Owner', 'self_approved' => false, 'recounted' => false, 'voucher' => 'CD/26-27/00001'])
        ->and($z['after_close'])->toBe([]);
});

it('keeps the Shifts page from those who neither open nor approve shifts', function () {
    $stock = User::factory()->create();
    rpRun($this, fn () => giveRole($stock, 'inventory', $this->branch));
    app(TenantAccess::class)->forget();

    $this->actingAs($stock)->get(route('shifts.index'))->assertForbidden();
});

it('takes only active expense accounts the software doesn’t post to itself, up to ten, at company level', function () {
    $key = fn (string $systemKey): string => rpRun($this, fn (): string => Account::query()->where('company_id', $this->company->id)->where('system_key', $systemKey)->sole()->id);

    foreach (['cash', 'cost_of_goods_sold', 'cash_short_over', 'round_off', 'depreciation', 'discount_given'] as $refused) {
        expect(fn () => rpChoose($this, [$key($refused)]))
            ->toThrow(InvalidArgumentException::class, 'Choose active accounts under Direct or Indirect expenses that are paid in cash, other than those the software posts to itself.');
    }

    rpChoose($this, [$key('stationery'), $key('rent')]);

    expect(rpRun($this, fn (): mixed => app(Settings::class)->get('shifts.petty_expense_accounts', $this->company)))
        ->toBe([$key('stationery'), $key('rent')]);
});

it('never offers an account nobody pays in cash, nor one the software posts to itself', function () {
    // The list is PettyExpenseAccounts::NEVER_CASH plus ChartOfAccounts::REQUIRED (#135's staging fix).
    expect(PettyExpenseAccounts::NEVER_CASH)->toBe(['depreciation', 'discount_given'])
        ->and(array_diff(PettyExpenseAccounts::NEVER_CASH, array_keys(ChartOfAccounts::STARTERS)))->toBe([]);

    $offered = rpRun($this, fn (): array => app(PettyExpenseAccounts::class)->eligible($this->company)->pluck('system_key')->all());
    $expenses = collect(ChartOfAccounts::accounts())
        ->filter(fn (array $account): bool => in_array($account[1], ['direct_expenses', 'indirect_expenses'], true))
        ->keys();

    // Every built-in expense account is offered, except those two and the software's own.
    expect($offered)->toEqualCanonicalizing($expenses->reject(fn (string $key): bool => PettyExpenseAccounts::notPaidInCash($key))->values()->all())
        ->and($offered)->not->toContain('depreciation', 'discount_given', 'round_off', 'stock_written_off', 'cost_of_goods_sold', 'cash_short_over')
        ->toContain('stationery', 'rent', 'misc_expenses');
});
