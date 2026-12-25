<?php

declare(strict_types=1);

use App\Accounting\DraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Audit\Actor;
use App\Authorization\RolePermissions;
use App\Business\CompanyService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Godown;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Role;
use App\Models\StockMove;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Stock\Godowns;
use App\Stock\OpeningStock;
use App\Support\FieldErrors;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Opening stock and the stock ledger (ADR 0032): what each item had in a
 * branch's main godown on the day the books begin, at cost, posted as
 * Dr Stock, Cr Difference in opening balances, with the database keeping
 * the stock moves worth what the voucher moves the Stock account by.
 *
 * The books begin on 1 Apr 2026. Rice is counted in kg (3 decimal places)
 * at a saved cost of ₹90 a kg, in bags of 25 kg; soap in pieces at ₹40,
 * in boxes of 12.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Stock shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->keeper = User::factory()->create();
    $this->accountant = User::factory()->create();
    $this->blind = User::factory()->create();

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'state_code' => '27']);
        $gwalior = $companies->createBranch($this->owner, $company, 'Gwalior', 'GWL');
        $indore = $companies->createBranch($this->owner, $company, 'Indore', 'IND');
        giveRole($this->keeper, 'inventory', $gwalior);
        giveRole($this->accountant, 'accountant', $company);
        giveRole($this->blind, osRole('Stock counter', ['stock.adjust']), $gwalior);

        $rice = osItem($this->owner, 'Basmati rice', 'kg', 9_000);
        $soap = osItem($this->owner, 'Neem soap', 'pcs', 4_000);
        $items = app(ItemService::class);

        return [
            'company' => $company,
            'gwalior' => $gwalior,
            'indore' => $indore,
            'rice' => $rice,
            'soap' => $soap,
            'bag' => $items->addPack($this->owner, $rice, Unit::query()->where('system_key', 'bag')->sole(), '25', 'both', null),
            'box' => $items->addPack($this->owner, $soap, Unit::query()->where('system_key', 'box')->sole(), '12', 'both', null),
            'service' => osItem($this->owner, 'Alteration', 'nos', 10_000, 'service'),
            'nocost' => osItem($this->owner, 'Loose sugar', 'kg', null),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }
});

function osItem(User $admin, string $name, string $unit, ?int $cost, string $kind = 'goods'): Item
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
function osRole(string $name, array $permissions): Role
{
    $role = Role::query()->create(['name' => $name, 'level' => 3, 'scope_type' => Role::SCOPE_BRANCH, 'limits' => roleLimits()]);
    RolePermissions::insert($role, $permissions);

    return $role->load('permissions');
}

function osVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

/** @return array{variant_id: string, quantity: string, pack_id: string|null, rate: string|null} */
function osRow(Item $item, string $quantity, ?ItemPack $pack = null, ?string $rate = null): array
{
    return ['variant_id' => osVariant($item)->id, 'quantity' => $quantity, 'pack_id' => $pack?->id, 'rate' => $rate];
}

function osAccount(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->sole();
}

function osMain(Branch $branch): Godown
{
    return Godown::query()->where('branch_id', $branch->id)->where('code', Godown::MAIN)->sole();
}

/**
 * @param  list<array<string, mixed>>  $rows
 */
function osPost(User $actor, Branch $branch, array $rows, ?string $entry = null): Voucher
{
    return app(OpeningStock::class)->post($actor, $branch, $entry ?? (string) Str::uuid7(), $rows, 'Counted on 31 March');
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, string> the refusals, by field
 */
function osRefusals(User $actor, Branch $branch, array $rows): array
{
    try {
        osPost($actor, $branch, $rows);
    } catch (FieldErrors $e) {
        return array_map(fn (array|string $messages): string => is_array($messages) ? (string) $messages[0] : $messages, $e->errors);
    }

    return [];
}

/**
 * Runs the deferred stock value checks now, then defers them again: SET
 * CONSTRAINTS lasts for the rest of the transaction, so later inserts in
 * the test's own transaction are checked at their commit, as in use.
 */
function osCheckNow(): void
{
    DB::statement('SET CONSTRAINTS public.vouchers_stock_value, public.stock_moves_stock_value IMMEDIATE');
    DB::statement('SET CONSTRAINTS public.vouchers_stock_value, public.stock_moves_stock_value DEFERRED');
}

/** @param array<string, mixed> $overrides */
function osRawMove(Voucher $voucher, Godown $godown, ItemVariant $variant, array $overrides = []): void
{
    DB::table('stock_moves')->insert([
        'id' => (string) Str::uuid7(),
        'tenant_id' => $voucher->tenant_id,
        'company_id' => $voucher->company_id,
        'voucher_id' => $voucher->id,
        'line_no' => 9,
        'posting_date' => $voucher->posting_date->toDateString(),
        'godown_id' => $godown->id,
        'variant_id' => $variant->id,
        'quantity' => '1',
        'value_paise' => 100,
        'created_at' => now(),
        'updated_at' => now(),
        ...$overrides,
    ]);
}

it('posts opening stock as Dr Stock, Cr Difference in opening balances, with its moves in the branch’s main godown, audited', function () {
    $this->context->run($this->tenant, function () {
        // 12.5 kg of rice at a typed ₹80 a kg; 2 boxes of soap at the saved ₹40 a piece.
        $voucher = osPost($this->keeper, $this->gwalior, [
            osRow($this->rice, '12.5', null, '80'),
            osRow($this->soap, '2', $this->box),
        ]);

        expect($voucher->kind)->toBe('opening_stock')
            ->and($voucher->number)->toBe('OB/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-04-01')
            ->and($voucher->posting_date->toDateString())->toBe('2026-04-01')
            ->and($voucher->total_paise)->toBe(196_000)
            ->and($voucher->lines()->get()->map(fn (VoucherLine $line): array => [$line->account_id, $line->debit_paise, $line->credit_paise])->all())
            ->toBe([
                [osAccount($this->company, 'stock')->id, 196_000, 0],
                [osAccount($this->company, 'opening_difference')->id, 0, 196_000],
            ]);

        $main = osMain($this->gwalior);
        expect($voucher->stockMoves()->get()->map(fn (StockMove $move): array => [$move->line_no, $move->godown_id, $move->variant_id, $move->quantity, $move->value_paise])->all())
            ->toBe([
                [1, $main->id, osVariant($this->rice)->id, '12.500', 100_000],
                [2, $main->id, osVariant($this->soap)->id, '24.000', 96_000],
            ]);

        $audit = DB::table('audit_log')->where('action', 'voucher.posted')->where('subject_id', $voucher->id)->sole();
        $new = json_decode((string) $audit->new_values, true);
        expect($new['stock'])->toHaveCount(2)
            // jsonb keeps its own key order.
            ->and($new['stock'][0]['entered'])->toEqual(['quantity' => '12.5', 'pack_id' => null, 'rate' => 'typed'])
            ->and($new['stock'][1]['entered'])->toEqual(['quantity' => '2', 'pack_id' => $this->box->id, 'rate' => 'saved'])
            ->and($new['stock'][1]['value_paise'])->toBe(96_000);
    });
});

it('converts packs to the base unit, keeps to the unit’s decimal places, and refuses each bad line by its field', function () {
    $this->context->run($this->tenant, function () {
        $refused = osRefusals($this->keeper, $this->gwalior, [
            osRow($this->soap, '1.5'),
            osRow($this->rice, '12.3456'),
            osRow($this->rice, '2', $this->box),
            osRow($this->rice, '0'),
            ['variant_id' => 'not-an-id', 'quantity' => '1'],
            osRow($this->service, '1'),
            osRow($this->rice, '1', null, 'abc'),
        ]);

        expect(array_keys($refused))->toBe([
            'lines.0.quantity', 'lines.1.quantity', 'lines.2.pack_id', 'lines.3.quantity',
            'lines.4.variant_id', 'lines.5.variant_id', 'lines.6.rate',
        ])
            ->and($refused['lines.0.quantity'])->toBe('That comes to part of a pcs, which isn’t split. Enter a whole number.')
            ->and($refused['lines.5.variant_id'])->toBe('“Alteration” is a service, so it has no stock.')
            ->and(Voucher::query()->count())->toBe(0);

        // Half a bag of rice is 12.5 kg, at the saved cost.
        $voucher = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '0.5', $this->bag)]);
        expect($voucher->stockMoves()->sole()->quantity)->toBe('12.500')
            ->and($voucher->total_paise)->toBe(112_500);

        expect(osRefusals($this->keeper, $this->gwalior, []))->toBe(['lines' => 'Enter at least one item, and at most 500.']);
    });
});

it('takes a typed rate only from someone who may see costs, the saved cost otherwise, and refuses an item with no cost', function () {
    $this->context->run($this->tenant, function () {
        expect(osRefusals($this->blind, $this->gwalior, [osRow($this->rice, '1', null, '80')]))
            ->toBe(['lines.0.rate' => 'Your role doesn’t allow “Cost and margin visibility”, so the saved cost is used. Leave the rate empty.'])
            ->and(osRefusals($this->blind, $this->gwalior, [osRow($this->nocost, '1')]))
            ->toBe(['lines.0.rate' => 'This item has no saved cost. Ask someone who can see costs to enter its rate.'])
            // Someone who can see costs is asked for the rate themselves.
            ->and(osRefusals($this->keeper, $this->gwalior, [osRow($this->nocost, '1')]))
            ->toBe(['lines.0.rate' => 'This item has no saved cost. Enter its rate.']);

        // Someone who can see costs prices it.
        $voucher = osPost($this->keeper, $this->gwalior, [osRow($this->nocost, '3', null, '42.50')]);
        expect($voucher->total_paise)->toBe(12_750);

        // A rate is per unit entered: ₹2,000 a bag of 25 kg.
        $bags = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '2', $this->bag, '2000')]);
        expect($bags->total_paise)->toBe(400_000)
            ->and($bags->stockMoves()->sole()->quantity)->toBe('50.000');

        $saved = osPost($this->blind, $this->gwalior, [osRow($this->rice, '2')]);
        expect($saved->total_paise)->toBe(18_000);
    });
});

it('refuses once the day the books begin is locked, and never posts opening stock late', function () {
    $this->context->run($this->tenant, function () {
        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-04-30');

        expect(fn () => osPost($this->keeper, $this->gwalior, [osRow($this->rice, '1')]))
            ->toThrow(InvalidArgumentException::class, 'The books are locked on the day they begin. Ask an Admin to unlock them to enter opening stock.')
            ->and(Voucher::query()->count())->toBe(0);
    });

    $this->actingAs($this->keeper)->get(route('opening-stock.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('book.locked', true)->where('book.can_unlock', false)->where('book.begin_on', '2026-04-01'));

    // The owner (an Admin) can unlock, so the page links to Financial years.
    $this->actingAs($this->owner)->get(route('opening-stock.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('book.locked', true)->where('book.can_unlock', true));
});

it('posts the same entry once', function () {
    $this->context->run($this->tenant, function () {
        $entry = (string) Str::uuid7();
        $first = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '1')], $entry);
        $again = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '1')], $entry);

        expect($again->id)->toBe($first->id)
            ->and(Voucher::query()->count())->toBe(1)
            ->and(StockMove::query()->count())->toBe(1);
    });
});

it('reverses opening stock with its moves, the other way round', function () {
    $this->context->run($this->tenant, function () {
        $original = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '12.5'), osRow($this->soap, '3')]);
        $reversal = app(PostingService::class)->reverse($this->accountant, $original, '2026-04-01', 'Counted twice');

        expect($reversal->kind)->toBe('reversal')
            ->and($reversal->stockMoves()->get()->map(fn (StockMove $move): array => [$move->variant_id, $move->quantity, $move->value_paise])->all())
            ->toBe([
                [osVariant($this->rice)->id, '-12.500', -112_500],
                [osVariant($this->soap)->id, '-3.000', -12_000],
            ])
            ->and((int) StockMove::query()->sum('value_paise'))->toBe(0)
            ->and(StockMove::query()->where('variant_id', osVariant($this->rice)->id)->get()->sum(fn (StockMove $move): float => (float) $move->quantity))->toEqual(0);
    });
});

it('has the database keep a voucher’s stock worth what it moves the Stock account by, and fail closed without a business', function () {
    $this->context->run($this->tenant, function () {
        $voucher = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '1')]);
        $main = osMain($this->gwalior);

        // A move added later, worth ₹1 the Stock account never saw.
        expectSqlState('23514', function () use ($voucher, $main) {
            osRawMove($voucher, $main, osVariant($this->rice));
            osCheckNow();
        });

        // Nor one worth nothing, nor a pair worth nothing in all: a voucher's
        // moves are fixed when it is posted, as its lines are.
        expectSqlState('23514', function () use ($voucher, $main) {
            osRawMove($voucher, $main, osVariant($this->rice), ['value_paise' => 0]);
            osCheckNow();
        });
        expectSqlState('23514', function () use ($voucher, $main) {
            osRawMove($voucher, $main, osVariant($this->rice), ['quantity' => '5', 'value_paise' => 500]);
            osRawMove($voucher, $main, osVariant($this->rice), ['line_no' => 10, 'quantity' => '-5', 'value_paise' => -500]);
            osCheckNow();
        });
        expect($voucher->refresh()->stock_move_count)->toBe(1)
            ->and($voucher->stockMoves()->count())->toBe(1);

        // A voucher with no stock passes the check, but not when its rows
        // can't be seen: no business set.
        DB::transaction(function () {
            osRawVoucher($this->company);
            osCheckNow();
        });
        expectSqlState('23514', function () {
            osRawVoucher($this->company);
            DB::select("SELECT set_config('app.tenant_id', '', true)");
            osCheckNow();
        });
    });
});

/** A voucher row written straight into the table, with no lines or moves. */
function osRawVoucher(Company $company): void
{
    $id = (string) Str::uuid7();

    DB::table('vouchers')->insert([
        'id' => $id,
        'tenant_id' => $company->tenant_id,
        'company_id' => $company->id,
        'financial_year_id' => FinancialYear::query()->where('company_id', $company->id)->value('id'),
        'kind' => 'journal',
        'number' => 'T/'.substr($id, -8),
        'document_date' => '2026-12-01',
        'posting_date' => '2026-12-01',
        'reported_late' => false,
        'source_type' => 'journal_entry',
        'source_id' => (string) Str::uuid7(),
        'action' => 'post',
        'content_hash' => str_repeat('a', 64),
        'line_count' => 2,
        'stock_move_count' => 0,
        'total_paise' => 100,
        'posted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('has the database refuse a move into another company’s godown, of a service, of no quantity, and any change', function () {
    $this->context->run($this->tenant, function () {
        $voucher = osPost($this->keeper, $this->gwalior, [osRow($this->rice, '1')]);
        $other = app(CompanyService::class)->create($this->owner, ['name' => 'Other Stores', 'state_code' => '27']);
        $elsewhere = app(CompanyService::class)->createBranch($this->owner, $other, 'Bhopal', 'BPL');
        $main = osMain($this->gwalior);

        expectSqlState('23514', fn () => osRawMove($voucher, osMain($elsewhere), osVariant($this->rice), ['value_paise' => 0]));
        expectSqlState('23514', fn () => osRawMove($voucher, $main, osVariant($this->service), ['value_paise' => 0]));
        expectSqlState('23514', fn () => osRawMove($voucher, $main, osVariant($this->rice), ['quantity' => '0', 'value_paise' => 0]));
        expectSqlState('23514', fn () => osRawMove($voucher, $main, osVariant($this->rice), ['quantity' => '-1', 'value_paise' => 100]));

        $move = $voucher->stockMoves()->sole();
        expectSqlState('42501', fn () => DB::table('stock_moves')->where('id', $move->id)->update(['quantity' => '2']));
        expectSqlState('42501', fn () => DB::table('stock_moves')->where('id', $move->id)->delete());
    });
});

it('never lets a journal touch the Stock account or the Difference in opening balances, and still reverses an opening entry', function () {
    $this->context->run($this->tenant, function () {
        $stock = osAccount($this->company, 'stock')->id;
        $difference = osAccount($this->company, 'opening_difference')->id;
        $cash = osAccount($this->company, 'cash')->id;

        try {
            app(PostingService::class)->post($this->accountant, $this->company, new VoucherDraft('journal', 'journal_entry', (string) Str::uuid7(), '2026-12-01', [
                new DraftLine($stock, 10_000, 0),
                new DraftLine($difference, 0, 10_000),
                new DraftLine($cash, 5_000, 0),
                new DraftLine($difference, 0, 5_000),
            ], null, false));
            $this->fail('A journal on the Stock account or the opening difference was posted.');
        } catch (FieldErrors $e) {
            expect($e->errors['lines.0.account_id'] ?? null)->toContain('Stock changes only with stock entries, such as opening stock, so the books and the stock agree. Choose another account.')
                ->and($e->errors['lines.1.account_id'] ?? null)->toContain('Difference in opening balances changes only with opening balances and opening stock. Correct those instead.')
                ->and($e->errors['lines.3.account_id'] ?? null)->toContain('Difference in opening balances changes only with opening balances and opening stock. Correct those instead.')
                ->and($e->errors)->not->toHaveKey('lines.2.account_id');
        }

        // Opening balances still put what's left over there, and a reversal
        // of an opening entry still takes it back out.
        $posting = app(PostingService::class);
        $opening = $posting->post($this->accountant, $this->company, new VoucherDraft('opening', 'opening_entry', (string) Str::uuid7(), '', [
            new DraftLine($cash, 20_000, 0),
        ]));
        $reversal = $posting->reverse($this->accountant, $opening, '2026-04-01', 'Entered twice');
        expect($opening->lines()->where('account_id', $difference)->value('credit_paise'))->toBe(20_000)
            ->and($reversal->lines()->where('account_id', $difference)->value('debit_paise'))->toBe(20_000);
    });

    // Neither is offered for a journal.
    $this->actingAs($this->accountant)->get(route('journals.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('book.accounts', fn ($accounts) => collect($accounts)->pluck('name')->intersect(['Stock', 'Difference in opening balances'])->isEmpty()));
});

it('makes a main godown with each branch, and for older branches on deploy', function () {
    $this->context->run($this->tenant, function () {
        expect(osMain($this->gwalior)->name)->toBe('Main godown')
            ->and(DB::table('audit_log')->where('action', 'godown.created')->count())->toBe(2);

        // A branch from before the stock ledger.
        $older = new Branch(['company_id' => $this->company->id, 'name' => 'Old branch', 'code' => 'OLD']);
        $older->save();

        $godowns = app(Godowns::class);
        expect($godowns->prepareAll())->toBe(1)
            ->and(osMain($older)->code)->toBe(Godown::MAIN)
            ->and($godowns->prepareAll())->toBe(0)
            ->and($godowns->main($older, Actor::system())->id)->toBe(osMain($older)->id);
    });
});

it('needs stock.adjust at the branch, and never posts for support access', function () {
    $this->context->run($this->tenant, function () {
        expect(fn () => osPost($this->keeper, $this->indore, [osRow($this->rice, '1')]))
            ->toThrow(AuthorizationException::class, 'You need the permission “Adjust and transfer stock” at this branch.')
            ->and(fn () => osPost($this->accountant, $this->gwalior, [osRow($this->rice, '1')]))
            ->toThrow(AuthorizationException::class);

        $superAdmin = User::factory()->superAdmin()->create();
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        $elevation = (new SupportElevation)->forceFill(['id' => (string) Str::uuid7(), 'permissions' => ['stock.adjust']]);
        app(SupportContext::class)->start($session, [$elevation]);

        try {
            expect(fn () => osPost($this->keeper, $this->gwalior, [osRow($this->rice, '1')]))
                ->toThrow(AuthorizationException::class, 'Support access never posts to the books');
        } finally {
            app(SupportContext::class)->clear();
        }

        expect(Voucher::query()->count())->toBe(0);
    });

    // The page: only branches where they hold it; another is not found.
    $this->actingAs($this->accountant)->get(route('opening-stock.create'))->assertForbidden();
    $this->actingAs($this->keeper)->get(route('opening-stock.create', ['branch' => $this->indore->id]))->assertNotFound();
    $this->actingAs($this->keeper)->post(route('opening-stock.store'), [
        'branch_id' => $this->indore->id,
        'entry_id' => (string) Str::uuid7(),
        'lines' => [osRowOutside($this, 'rice', '1')],
    ])->assertSessionHasErrors(['opening_stock']);
});

/** A row built outside the tenant context, for a request. */
function osRowOutside(object $test, string $item, string $quantity, ?string $rate = null): array
{
    return $test->context->run($test->tenant, fn (): array => osRow($test->{$item}, $quantity, null, $rate));
}

/** The page's itemLookup prop, by a partial reload as $user. */
function osLookup(object $test, User $user, string $search): TestResponse
{
    $version = $test->actingAs($user)->get(route('opening-stock.create'))->viewData('page')['version'];

    $response = $test->actingAs($user)->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'stock/opening-stock',
        'X-Inertia-Partial-Data' => 'itemLookup',
    ])->get(route('opening-stock.create', ['item_search' => $search]));
    // Headers stay on the test case for its later requests otherwise.
    $test->flushHeaders();

    return $response;
}

it('shows the page with the branch’s books, finds goods with their units, and hides costs from those who can’t see them', function () {
    $version = $this->actingAs($this->keeper)->get(route('opening-stock.create'))->viewData('page')['version'];
    $response = assertMaxQueries(30, fn () => $this->actingAs($this->keeper)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Inertia-Partial-Component' => 'stock/opening-stock', 'X-Inertia-Partial-Data' => 'itemLookup'])
        ->get(route('opening-stock.create', ['item_search' => 'Basmati'])));
    $this->flushHeaders();

    $response->assertOk();
    $lookup = $response->json('props.itemLookup');
    expect($lookup['items'])->toHaveCount(1)
        ->and($lookup['items'][0]['unit'])->toBe('kg')
        ->and($lookup['items'][0]['per_unit'])->toBe('kg')
        ->and($lookup['items'][0]['decimals'])->toBe(3)
        ->and($lookup['items'][0]['variants'][0]['cost_paise'])->toBe(9_000)
        ->and($lookup['items'][0]['packs'])->toBe([['id' => $this->bag->id, 'unit' => 'Bag', 'per_unit' => 'bag', 'factor' => '25']]);

    $this->actingAs($this->keeper)->get(route('opening-stock.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stock/opening-stock')
            ->where('branches', [['id' => $this->gwalior->id, 'name' => 'Gwalior']])
            ->where('book.branch_id', $this->gwalior->id)
            ->where('book.godown', 'Main godown')
            ->where('book.begin_on', '2026-04-01')
            ->where('book.locked', false)
            ->where('canSeeCost', true)
            ->missing('itemLookup'));

    // Services aren't found; costs are hidden from a role that can't see them.
    expect(osLookup($this, $this->blind, 'Alteration')->json('props.itemLookup.items'))->toBe([])
        ->and(osLookup($this, $this->blind, 'Loose sugar')->json('props.itemLookup.items.0.variants.0'))
        ->toMatchArray(['cost_paise' => null, 'has_cost' => false]);
});

it('saves from the page, says so, lists the entry, and posts in the same number of queries however many lines', function () {
    $count = function (int $lines): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->keeper)->post(route('opening-stock.store'), [
            'branch_id' => $this->gwalior->id,
            'entry_id' => (string) Str::uuid7(),
            'lines' => array_fill(0, $lines, osRowOutside($this, 'rice', '1')),
        ])->assertSessionHasNoErrors()->assertRedirect(route('opening-stock.create', ['branch' => $this->gwalior->id]));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    // The first voucher of the series sets up its numbering: one query, once.
    $count(1);
    expect($count(2))->toBe($count(8));

    $this->actingAs($this->keeper)->get(route('opening-stock.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('book.posted', 3)
            ->where('book.posted.0.items', 8)
            ->where('book.posted.0.value_paise', 72_000)
            ->where('book.posted.0.reversed', false)
            ->where('book.posted.0.link', false));

    // A bad line comes back by its field.
    $this->actingAs($this->keeper)->post(route('opening-stock.store'), [
        'branch_id' => $this->gwalior->id,
        'entry_id' => (string) Str::uuid7(),
        'lines' => [osRowOutside($this, 'soap', '1.5')],
    ])->assertSessionHasErrors(['lines.0.quantity']);
});

it('shows a voucher’s stock, and flags the difference in opening balances on the trial balance', function () {
    $voucher = $this->context->run($this->tenant, fn (): Voucher => osPost($this->keeper, $this->gwalior, [osRow($this->rice, '12.5')]));

    $this->actingAs($this->accountant)->get(route('vouchers.show', $voucher->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.kind', 'opening_stock')
            ->where('voucher.stock', [[
                'line_no' => 1,
                'item' => 'Basmati rice',
                'variant' => null,
                'godown' => 'Main godown',
                'quantity' => '12.5',
                'unit' => 'kg',
                'per_unit' => 'kg',
                'value_paise' => 112_500,
                'value_only' => null,
            ]]));

    $this->actingAs($this->accountant)->get(route('trial-balance.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('book.balanced', true)
            ->where('book.opening_difference', -112_500)
            ->where('book.opening_closed', false));

    $this->context->run($this->tenant, fn () => app(FinancialYears::class)->lock($this->owner, $this->company, '2026-04-30'));

    $this->actingAs($this->accountant)->get(route('trial-balance.index'))
        ->assertInertia(fn (Assert $page) => $page->where('book.opening_closed', true));
});
