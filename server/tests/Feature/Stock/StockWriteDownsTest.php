<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Authorization\RolePermissions;
use App\Business\CompanyService;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Godown;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Role;
use App\Models\StockMove;
use App\Models\StockWriteDown;
use App\Models\StockWriteDownLine;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Stock\OpeningStock;
use App\Stock\StockAdjustments;
use App\Stock\StockLedger;
use App\Stock\StockWriteDowns;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Writing stock down to net realisable value (ADR 0032 amendment of
 * 25 Dec 2026, #121; provisional until the CA confirms).
 *
 * Today is 25 Dec 2026. Old shampoo cost ₹100 a piece and now sells at ₹80
 * with 5% GST included: ₹76.19 without GST, less 10% selling cost
 * (₹7.62), is an NRV of ₹68.57. Ten pieces worth ₹1,000 are worth ₹685.70
 * at NRV, so ₹314.30 is written down. Rice sells above its cost; nobody
 * holds sugar.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Writing-down shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Owner']);
    $this->blind = User::factory()->create();
    $this->viewer = User::factory()->create();

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'state_code' => '27']);
        $gwalior = $companies->createBranch($this->owner, $company, 'Gwalior', 'GWL');
        // Adjusts stock, but without seeing its cost.
        $counter = Role::query()->create(['name' => 'Stock counter', 'level' => 3, 'scope_type' => Role::SCOPE_BRANCH, 'limits' => roleLimits()]);
        RolePermissions::insert($counter, ['stock.adjust']);
        giveRole($this->blind, $counter->load('permissions'), $gwalior);
        // Sees stock, but not its cost.
        $looker = Role::query()->create(['name' => 'Stock looker', 'level' => 3, 'scope_type' => Role::SCOPE_BRANCH, 'limits' => roleLimits()]);
        RolePermissions::insert($looker, ['stock.view']);
        giveRole($this->viewer, $looker->load('permissions'), $gwalior);

        return [
            'company' => $company,
            'gwalior' => $gwalior,
            'shampoo' => wdItem($this->owner, 'Old shampoo', 'pcs', 10_000, 8_000),
            'rice' => wdItem($this->owner, 'Basmati rice', 'kg', 9_000, 50_000),
            'sugar' => wdItem($this->owner, 'Loose sugar', 'kg', 4_000, 3_000),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }

    // Found under the business's row-level security, so outside it too.
    $this->shampooId = $this->context->run($this->tenant, fn (): string => wdVariant($this->shampoo)->id);
});

function wdItem(User $admin, string $name, string $unit, int $cost, int $price): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => null,
        'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => $price, 'sale_price_paise' => $price, 'cost_paise' => $cost]);
}

function wdVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

function wdAccount(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->sole();
}

/** @param array<string, string> $rows quantity at a rate, by item name */
function wdOpening(User $actor, Branch $branch, array $rows): void
{
    app(OpeningStock::class)->post($actor, $branch, (string) Str::uuid7(), array_map(
        fn (array $row): array => ['variant_id' => wdVariant($row[0])->id, 'quantity' => $row[1], 'pack_id' => null, 'rate' => $row[2]],
        $rows,
    ));
}

/** Units that leave the branch: written off as damaged on $date. */
function wdLeave(User $actor, Branch $branch, Item $item, string $quantity, string $date): Voucher
{
    return app(StockAdjustments::class)->post($actor, $branch, (string) Str::uuid7(), 'damage', null, $date, false, [
        ['variant_id' => wdVariant($item)->id, 'quantity' => $quantity, 'pack_id' => null, 'rate' => null],
    ], false);
}

/** @param list<array{0: Item, 1: string}> $lines item and NRV in rupees */
function wdPost(User $actor, Branch $branch, string $asOn, array $lines, string $reason = 'Season over: selling below cost', ?string $entry = null): StockWriteDown
{
    return app(StockWriteDowns::class)->post($actor, $branch, $entry ?? (string) Str::uuid7(), $asOn, $reason, null, '10', array_map(
        fn (array $line): array => ['variant_id' => wdVariant($line[0])->id, 'nrv' => $line[1]],
        $lines,
    ));
}

/**
 * @param  list<mixed>  $rows
 * @return array<string, string>
 */
function wdRefusals(User $actor, Branch $branch, string $asOn, array $rows, string $reason = 'Season over'): array
{
    try {
        app(StockWriteDowns::class)->post($actor, $branch, (string) Str::uuid7(), $asOn, $reason, null, '10', $rows);
    } catch (FieldErrors $e) {
        return array_map(fn (array|string $messages): string => is_array($messages) ? (string) $messages[0] : $messages, $e->errors);
    }

    return [];
}

/** @return array{0: int, 1: int} quantity in thousandths and value at the branch on $day */
function wdOnHand(Branch $branch, Item $item, string $day = '2026-12-25'): array
{
    $row = app(StockLedger::class)->onHandAt([wdVariant($item)->id], [$branch], $day)[0] ?? ['quantity' => 0, 'value_paise' => 0];

    return [$row['quantity'], $row['value_paise']];
}

/** @return list<array{0: string, 1: int, 2: int}> */
function wdLines(Voucher $voucher): array
{
    return $voucher->lines()->with('account:id,system_key')->get()
        ->map(fn (VoucherLine $line): array => [(string) $line->account->system_key, $line->debit_paise, $line->credit_paise])->all();
}

/** @return list<array{0: string, 1: string, 2: int}> */
function wdMoves(Voucher $voucher): array
{
    return $voucher->stockMoves()->get()->map(fn (StockMove $move): array => [$move->variant_id, $move->quantity, $move->value_paise])->all();
}

it('offers what is below cost at NRV, and writes it down today: Dr the write-down account, Cr Stock, value only, audited', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100'], [$this->rice, '5', '90']]);

        // Rice sells above cost, and nobody holds sugar: only the shampoo is offered.
        $offer = app(StockWriteDowns::class)->offer($this->owner, $this->gwalior, '2026-12-25', null, '10');
        expect($offer['more'])->toBeFalse()
            ->and($offer['lines'])->toHaveCount(1)
            ->and($offer['lines'][0])->toMatchArray([
                'variant_id' => $this->shampooId,
                'item' => 'Old shampoo',
                'held_on_date' => '10',
                'held_now' => '10',
                'value_on_date_paise' => 100_000,
                'selling_price_paise' => 7_619,
                'selling_cost_paise' => 762,
                'offered_nrv_paise' => 6_857,
            ]);

        $run = wdPost($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '68.57']]);
        $voucher = $run->voucher;

        expect($voucher->kind)->toBe('stock_write_down')
            ->and($voucher->number)->toBe('WD/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-12-25')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-25')
            ->and($voucher->narration)->toBe('Season over: selling below cost')
            ->and($voucher->total_paise)->toBe(31_430)
            ->and(wdLines($voucher))->toBe([['stock_nrv_written_down', 31_430, 0], ['stock', 0, 31_430]])
            // No quantity moves: only the value.
            ->and(wdMoves($voucher))->toBe([[$this->shampooId, '0.000', -31_430]])
            ->and($run->correction_voucher_id)->toBeNull()
            ->and(wdOnHand($this->gwalior, $this->shampoo))->toBe([10_000, 68_570]);

        $account = wdAccount($this->company, 'stock_nrv_written_down');
        expect($account->shownName())->toBe('Stock written down to net realisable value')
            ->and(DB::table('account_groups')->where('id', $account->group_id)->value('system_key'))->toBe('direct_expenses');

        expect($run->kind)->toBe('write_down')
            ->and($run->as_on->toDateString())->toBe('2026-12-25')
            ->and($run->reason)->toBe('Season over: selling below cost')
            ->and($run->selling_cost_paise)->toBeNull()
            ->and($run->created_by)->toBe($this->owner->id);

        $line = StockWriteDownLine::query()->sole();
        expect([$line->held_on_date, $line->held_now, $line->value_on_date_paise, $line->selling_price_paise, $line->selling_cost_paise, $line->offered_nrv_paise, $line->nrv_paise, $line->amount_paise, $line->corrected_paise])
            ->toBe(['10.000', '10.000', 100_000, 7_619, 762, 6_857, 6_857, 31_430, 0]);

        $audit = DB::table('audit_log')->where('action', 'stock.written_down')->sole();
        expect($audit->subject_type)->toBe('stock_write_down')
            ->and($audit->subject_id)->toBe($run->id)
            ->and(json_decode((string) $audit->new_values, true))->toMatchArray([
                'branch' => 'Gwalior',
                'as_on' => '2026-12-25',
                'reason' => 'Season over: selling below cost',
                'selling_cost_percent' => '10',
                'lines' => 1,
                'amount_paise' => 31_430,
                'corrected_paise' => 0,
                'voucher' => 'WD/26-27/00001',
                'correction_voucher' => null,
            ]);

        // What is left goes out at its new average, ₹68.57 a piece.
        expect(wdLeave($this->owner, $this->gwalior, $this->shampoo, '1', '2026-12-25')->total_paise)->toBe(6_857);

        // Nothing at NRV is offered again: the stock is no longer above it.
        expect(app(StockWriteDowns::class)->offer($this->owner, $this->gwalior, '2026-12-25', null, '10')['lines'])->toBe([]);
    });
});

it('posts a run once, however often it is sent', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        $entry = (string) Str::uuid7();

        $first = wdPost($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '68.57']], entry: $entry);
        $again = wdPost($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '68.57']], entry: $entry);

        expect($again->id)->toBe($first->id)
            ->and(Voucher::query()->where('kind', 'stock_write_down')->count())->toBe(1)
            ->and(StockWriteDownLine::query()->count())->toBe(1);
    });
});

it('dates a backdated run on its day for what was held then, and brings the departed units’ share back from cost of goods sold today', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        // 4 pieces left on 22 Dec, at the old ₹100.
        wdLeave($this->owner, $this->gwalior, $this->shampoo, '4', '2026-12-22');

        $offer = app(StockWriteDowns::class)->offer($this->owner, $this->gwalior, '2026-12-20', null, '10');
        expect($offer['lines'][0])->toMatchArray(['held_on_date' => '10', 'held_now' => '6', 'value_on_date_paise' => 100_000, 'offered_nrv_paise' => 6_857]);

        $run = wdPost($this->owner, $this->gwalior, '2026-12-20', [[$this->shampoo, '68.57']]);
        $voucher = $run->voucher;
        $correction = $run->correctionVoucher;

        expect($voucher->number)->toBe('WD/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-12-20')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-20')
            ->and($voucher->total_paise)->toBe(31_430)
            ->and($correction)->not->toBeNull();

        // 4 of the 10 had left: 4/10 of ₹314.30 is ₹125.72.
        expect($correction?->number)->toBe('WD/26-27/00002')
            ->and($correction?->kind)->toBe('stock_write_down')
            ->and($correction?->document_date->toDateString())->toBe('2026-12-25')
            ->and($correction?->posting_date->toDateString())->toBe('2026-12-25')
            ->and($correction?->narration)->toBe('Write-down WD/26-27/00001: the share of units that left after 20 Dec 2026, back from cost of goods sold')
            ->and($correction?->total_paise)->toBe(12_572)
            ->and(wdLines($correction))->toBe([['stock', 12_572, 0], ['cost_of_goods_sold', 0, 12_572]])
            ->and(wdMoves($correction))->toBe([[$this->shampooId, '0.000', 12_572]]);

        $line = StockWriteDownLine::query()->sole();
        expect([$line->held_on_date, $line->held_now, $line->amount_paise, $line->corrected_paise])->toBe(['10.000', '6.000', 31_430, 12_572]);

        // On the day: 10 at NRV. Now: the 6 left at NRV, ₹411.42.
        expect(wdOnHand($this->gwalior, $this->shampoo, '2026-12-20'))->toBe([10_000, 68_570])
            ->and(wdOnHand($this->gwalior, $this->shampoo))->toBe([6_000, 41_142]);

        expect(json_decode((string) DB::table('audit_log')->where('action', 'stock.written_down')->sole()->new_values, true))
            ->toMatchArray(['amount_paise' => 31_430, 'corrected_paise' => 12_572, 'voucher' => 'WD/26-27/00001', 'correction_voucher' => 'WD/26-27/00002']);
    });
});

it('follows weighted average for stock bought after a backdated day: each move out took its share of the write-down', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        // After the day: 10 more at ₹100 (saved cost), then 15 of the 20 out.
        app(StockAdjustments::class)->post($this->owner, $this->gwalior, (string) Str::uuid7(), 'found', null, '2026-12-21', false, [
            ['variant_id' => $this->shampooId, 'quantity' => '10', 'pack_id' => null, 'rate' => null],
        ], false);
        wdLeave($this->owner, $this->gwalior, $this->shampoo, '15', '2026-12-22');

        $run = wdPost($this->owner, $this->gwalior, '2026-12-20', [[$this->shampoo, '68.57']]);

        // 3/4 of ₹314.30 left at the old value, not 5/10: the 5 now held are
        // worth what they would be had the write-down been posted on the day,
        // ₹1,685.70 for 20, a quarter of it.
        expect($run->voucher->total_paise)->toBe(31_430)
            ->and($run->correctionVoucher?->total_paise)->toBe(23_573)
            ->and(wdOnHand($this->gwalior, $this->shampoo))->toBe([5_000, 42_143]);
    });
});

it('brings the whole write-down back when every unit has left, so nothing is left over at nil stock', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        wdLeave($this->owner, $this->gwalior, $this->shampoo, '10', '2026-12-22');

        $run = wdPost($this->owner, $this->gwalior, '2026-12-20', [[$this->shampoo, '68.57']]);

        expect($run->correctionVoucher?->total_paise)->toBe(31_430)
            ->and(wdOnHand($this->gwalior, $this->shampoo))->toBe([0, 0])
            ->and(app(StockLedger::class)->leftovers('2026-12-25'))->toBe([]);
    });
});

it('refuses what isn’t below cost, what would be worth nothing, stock not held, and a run without a reason or dated ahead', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100'], [$this->rice, '5', '90']]);
        $row = fn (Item $item, string $nrv): array => ['variant_id' => wdVariant($item)->id, 'nrv' => $nrv];

        expect(wdRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->rice, '95')]))
            ->toBe(['lines.0.nrv' => 'This isn’t below its cost of ₹90 / kg on that day, so there is nothing to write down.'])
            ->and(wdRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->shampoo, '0')]))
            ->toBe(['lines.0.nrv' => 'At this value the stock would be worth nothing. Write it off with a stock adjustment instead.'])
            ->and(wdRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->sugar, '10')]))
            ->toBe(['lines.0.variant_id' => 'None of this item was held at the branch on that day.'])
            ->and(wdRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->shampoo, '50'), $row($this->shampoo, '60')]))
            ->toBe(['lines.1.variant_id' => 'Choose each item once.'])
            ->and(wdRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->shampoo, 'fifty')]))
            ->toBe(['lines.0.nrv' => 'Enter the net realisable value in rupees, such as 12.50.'])
            ->and(wdRefusals($this->owner, $this->gwalior, '2026-12-25', []))
            ->toBe(['lines' => 'Enter at least one item, and at most 500.'])
            // Every refusal of the run at once.
            ->and(wdRefusals($this->owner, $this->gwalior, '2026-12-26', [$row($this->shampoo, '50')], reason: '  '))
            ->toBe(['reason' => 'Say why the stock is being written down.', 'as_on' => 'A write-down can’t be dated after today.']);

        expect(Voucher::query()->where('kind', 'stock_write_down')->count())->toBe(0)
            ->and(StockWriteDown::query()->count())->toBe(0);
    });
});

it('refuses a day in locked books, and anyone who can’t adjust stock and see its cost', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        $rows = [['variant_id' => $this->shampooId, 'nrv' => '68.57']];

        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-12-20');
        expect(array_keys(wdRefusals($this->owner, $this->gwalior, '2026-12-20', $rows)))->toBe(['as_on']);

        expect(fn () => wdRefusals($this->blind, $this->gwalior, '2026-12-25', $rows))
            ->toThrow(AuthorizationException::class, 'Writing stock down needs')
            ->and(fn () => wdRefusals($this->viewer, $this->gwalior, '2026-12-25', $rows))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(StockWriteDowns::class)->offer($this->blind, $this->gwalior, '2026-12-25', null, null))
            ->toThrow(AuthorizationException::class)
            ->and(app(StockWriteDowns::class)->may($this->blind, $this->gwalior))->toBeFalse()
            ->and(app(StockWriteDowns::class)->may($this->owner, $this->gwalior))->toBeTrue();
    });
});

it('never reverses a write-down: a later run writes it back', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        $run = wdPost($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '68.57']]);

        expect(fn () => app(PostingService::class)->reverse($this->owner, $run->voucher, '2026-12-25', 'Typed the wrong NRV'))
            ->toThrow(InvalidArgumentException::class, 'A write-down to net realisable value isn’t reversed. If the value has risen, a later run writes it back.');
    });
});

it('has the database allow a move of no quantity only with a value, and only on a write-down or write-back voucher', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        $adjustment = wdLeave($this->owner, $this->gwalior, $this->shampoo, '1', '2026-12-25');
        $writeDown = wdPost($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '68.57']])->voucher;
        $main = Godown::query()->where('branch_id', $this->gwalior->id)->sole();
        $move = fn (Voucher $voucher, int $value) => DB::table('stock_moves')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $voucher->tenant_id,
            'company_id' => $voucher->company_id,
            'voucher_id' => $voucher->id,
            'line_no' => 9,
            'posting_date' => $voucher->posting_date->toDateString(),
            'godown_id' => $main->id,
            'variant_id' => $this->shampooId,
            'quantity' => '0',
            'value_paise' => $value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // No quantity on a stock adjustment: refused at once.
        expectSqlState('23514', fn () => $move($adjustment, -100));
        // No quantity and no value: refused even on a write-down.
        expectSqlState('23514', fn () => $move($writeDown, 0));

        expect(StockMove::query()->where('quantity', 0)->count())->toBe(1);
    });
});

it('shows value-only lines on the stock ledger as neither in nor out, labelled, with the balance after each', function () {
    $run = $this->context->run($this->tenant, function (): StockWriteDown {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        wdLeave($this->owner, $this->gwalior, $this->shampoo, '4', '2026-12-22');

        return wdPost($this->owner, $this->gwalior, '2026-12-20', [[$this->shampoo, '68.57']]);
    });

    $statement = $this->actingAs($this->owner)
        ->get(route('stock.ledger', ['variant' => $this->shampooId, 'branch' => $this->gwalior->id, 'from' => '2026-12-01', 'to' => '2026-12-25']))
        ->assertOk()
        ->viewData('page')['props']['statement'];

    expect([$statement['opening'], $statement['in'], $statement['out'], $statement['closing']])->toBe(['10', '0', '4', '6'])
        ->and($statement['opening_value_paise'])->toBe(100_000)
        ->and($statement['closing_value_paise'])->toBe(41_142)
        ->and(array_map(fn (array $line): array => [$line['number'], $line['value_only'], $line['quantity'], $line['balance'], $line['value_paise'], $line['value_balance_paise']], $statement['lines']))
        ->toBe([
            ['WD/26-27/00001', 'down', '0', '10', -31_430, 68_570],
            ['SA/26-27/00001', null, '-4', '6', -40_000, 28_570],
            ['WD/26-27/00002', 'up', '0', '6', 12_572, 41_142],
        ]);

    // Without cost, the values stay hidden; the label still shows.
    $hidden = $this->actingAs($this->viewer)
        ->get(route('stock.ledger', ['variant' => $this->shampooId, 'branch' => $this->gwalior->id, 'from' => '2026-12-01', 'to' => '2026-12-25']))
        ->viewData('page')['props']['statement'];
    expect($hidden['lines'][0]['value_only'])->toBe('down')
        ->and($hidden['lines'][0]['value_paise'])->toBeNull();

    expect($run->correction_voucher_id)->not->toBeNull();
});

it('shows a write-down’s reason and its other voucher on the voucher page, and offers no reversal', function () {
    $run = $this->context->run($this->tenant, function (): StockWriteDown {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        wdLeave($this->owner, $this->gwalior, $this->shampoo, '4', '2026-12-22');

        return wdPost($this->owner, $this->gwalior, '2026-12-20', [[$this->shampoo, '68.57']]);
    });
    $written = ['id' => $run->voucher_id, 'number' => 'WD/26-27/00001'];
    $corrected = ['id' => (string) $run->correction_voucher_id, 'number' => 'WD/26-27/00002'];

    $this->actingAs($this->owner)->get(route('vouchers.show', $run->voucher_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.kind', 'stock_write_down')
            ->where('voucher.write_down', ['id' => $run->id, 'kind' => 'write_down', 'reason' => 'Season over: selling below cost', 'as_on' => '2026-12-20', 'is_correction' => false, 'voucher' => $written, 'correction' => $corrected, 'linked' => []])
            ->where('voucher.stock.0.quantity', '0')
            ->where('voucher.stock.0.value_only', 'down')
            ->where('voucher.stock.0.value_paise', -31_430)
            ->where('canReverse', false));

    $this->actingAs($this->owner)->get(route('vouchers.show', (string) $run->correction_voucher_id))
        ->assertInertia(fn (Assert $page) => $page
            // Its own label: it writes value back, though its kind is the write-down's.
            ->where('voucher.kind', 'stock_write_down_correction')
            ->where('voucher.write_down.is_correction', true)
            ->where('voucher.stock.0.value_only', 'up')
            ->where('canReverse', false));
});

it('shows a run’s split per line, its values only to those who see cost, and only to those who see the branch’s stock', function () {
    $run = $this->context->run($this->tenant, function (): StockWriteDown {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]);
        wdLeave($this->owner, $this->gwalior, $this->shampoo, '4', '2026-12-22');

        return wdPost($this->owner, $this->gwalior, '2026-12-20', [[$this->shampoo, '68.57']]);
    });

    $response = assertMaxQueries(30, fn () => $this->actingAs($this->owner)->get(route('stock-write-downs.show', $run->id)));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('stock/write-down')
        ->where('run.reason', 'Season over: selling below cost')
        ->where('run.as_on', '2026-12-20')
        ->where('run.selling_cost_percent', '10')
        ->where('run.posted_by', 'Asha Owner')
        ->where('run.voucher.number', 'WD/26-27/00001')
        ->where('run.correction.number', 'WD/26-27/00002')
        ->where('run.correction.posting_date', '2026-12-25')
        ->where('run.lines.0.held_on_date', '10')
        ->where('run.lines.0.held_now', '6')
        ->where('run.lines.0.value_on_date_paise', 100_000)
        ->where('run.lines.0.nrv_paise', 6_857)
        ->where('run.lines.0.value_at_nrv_paise', 68_570)
        ->where('run.lines.0.amount_paise', 31_430)
        ->where('run.lines.0.corrected_paise', 12_572));

    $this->actingAs($this->viewer)->get(route('stock-write-downs.show', $run->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canSeeCost', false)
            ->where('run.lines.0.held_now', '6')
            ->where('run.lines.0.amount_paise', null)
            ->where('run.lines.0.corrected_paise', null));

    $this->actingAs($this->blind)->get(route('stock-write-downs.show', $run->id))->assertForbidden();
});

it('offers lines by a partial reload, posts the form, and keeps both to those who may write down', function () {
    $this->context->run($this->tenant, fn () => wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100']]));

    $this->actingAs($this->owner)->get(route('stock-write-downs.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stock/write-down-form')
            ->where('branchId', $this->gwalior->id)
            ->where('today', '2026-12-25')
            ->where('canSeeCost', true)
            ->missing('offer'));

    $version = $this->actingAs($this->owner)->get(route('stock-write-downs.create'))->viewData('page')['version'];
    $partial = fn (array $query) => $this->actingAs($this->owner)->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'stock/write-down-form',
        'X-Inertia-Partial-Data' => 'offer',
    ])->get(route('stock-write-downs.create', $query));

    assertMaxQueries(30, fn () => $partial(['branch' => $this->gwalior->id, 'as_on' => '2026-12-25', 'cost_basis' => 'percent', 'cost' => '10']))
        ->assertOk()
        ->assertJsonPath('props.offer.lines.0.item', 'Old shampoo')
        ->assertJsonPath('props.offer.lines.0.offered_nrv_paise', 6_857)
        ->assertJsonPath('props.offer.refused', null);
    $partial(['as_on' => '2026-12-25', 'cost_basis' => 'percent', 'cost' => '100'])
        ->assertJsonPath('props.offer.lines', [])
        ->assertJsonPath('props.offer.refused.cost', 'Enter a share below 100, such as 5 or 2.5.');
    // The partial reload's headers would stay on the requests below.
    $this->flushHeaders();

    $entry = (string) Str::uuid7();
    $form = [
        'branch_id' => $this->gwalior->id,
        'entry_id' => $entry,
        'as_on' => '2026-12-25',
        'reason' => 'Season over: selling below cost',
        'cost_basis' => 'percent',
        'cost' => '10',
        'lines' => [['variant_id' => $this->shampooId, 'nrv' => '68.57']],
    ];

    // Without cost, the form offers no branch and the save is refused.
    $this->actingAs($this->blind)->get(route('stock-write-downs.create'))
        ->assertInertia(fn (Assert $page) => $page->where('branches', [])->where('branchId', null));
    $this->actingAs($this->blind)->post(route('stock-write-downs.store'), $form)->assertSessionHasErrors('write_down');
    $this->actingAs($this->viewer)->post(route('stock-write-downs.store'), $form)->assertForbidden();

    // A refused save goes back to the page it came from, whose URL has the
    // day: the lines come with the page again, to show the refusal by them.
    $shown = route('stock-write-downs.create', ['branch' => $this->gwalior->id, 'as_on' => '2026-12-25', 'cost_basis' => 'percent', 'cost' => '10']);
    $this->actingAs($this->owner)->from($shown)->post(route('stock-write-downs.store'), [...$form, 'lines' => [['variant_id' => $this->shampooId, 'nrv' => '0']]])
        ->assertSessionHasErrors('lines.0.nrv')
        ->assertRedirect($shown);
    $this->actingAs($this->owner)->get($shown)
        ->assertInertia(fn (Assert $page) => $page
            ->where('offer.lines.0.variant_id', $this->shampooId)
            ->where('offer.lines.0.offered_nrv_paise', 6_857));

    $this->actingAs($this->owner)->post(route('stock-write-downs.store'), $form)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('stock-write-downs.show', $entry));

    expect($this->context->run($this->tenant, fn (): int => StockWriteDown::query()->count()))->toBe(1);
});

it('returns every refusal at once: the reason, the day and each line together, from the form too', function () {
    $this->context->run($this->tenant, function () {
        wdOpening($this->owner, $this->gwalior, [[$this->shampoo, '10', '100'], [$this->rice, '5', '90']]);
        $rows = [['variant_id' => $this->shampooId, 'nrv' => '120'], ['variant_id' => wdVariant($this->rice)->id, 'nrv' => '95']];

        // No reason, and neither line below cost.
        expect(wdRefusals($this->owner, $this->gwalior, '2026-12-25', $rows, reason: ''))->toBe([
            'reason' => 'Say why the stock is being written down.',
            'lines.0.nrv' => 'This isn’t below its cost of ₹100 / pc on that day, so there is nothing to write down.',
            'lines.1.nrv' => 'This isn’t below its cost of ₹90 / kg on that day, so there is nothing to write down.',
        ]);

        // A locked day, and a line not below cost.
        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-12-20');
        expect(array_keys(wdRefusals($this->owner, $this->gwalior, '2026-12-20', [$rows[0]])))->toBe(['as_on', 'lines.0.nrv']);
    });

    $this->actingAs($this->owner)->post(route('stock-write-downs.store'), [
        'branch_id' => $this->gwalior->id,
        'entry_id' => (string) Str::uuid7(),
        'as_on' => '2026-12-25',
        'reason' => '',
        'cost_basis' => 'percent',
        'cost' => '10',
        'lines' => [['variant_id' => $this->shampooId, 'nrv' => '120']],
    ])->assertSessionHasErrors(['reason', 'lines.0.nrv']);

    expect($this->context->run($this->tenant, fn (): int => StockWriteDown::query()->count()))->toBe(0);
});
