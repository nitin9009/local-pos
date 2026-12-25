<?php

declare(strict_types=1);

use App\Accounting\PostingService;
use App\Authorization\RolePermissions;
use App\Business\CompanyService;
use App\Items\ItemService;
use App\Models\Branch;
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
use App\Stock\StockWriteBacks;
use App\Stock\StockWriteDowns;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Writing back a write-down to net realisable value (ADR 0032 amendment of
 * 25 Dec 2026, #121 part 2; provisional until the CA confirms).
 *
 * Today is 25 Dec 2026. As on staging: old shampoo cost ₹100 a piece and
 * sells at ₹80 with 5% GST included. Ten pieces were written down on 22 Dec
 * to ₹68.57 (WD/26-27/00001, ₹314.30); four left today. Soap cost ₹50 and
 * sells at ₹40; five pieces were written down today to ₹30 (₹100). Rice was
 * never written down; nobody holds sugar.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Writing-back shop');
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
            'shampoo' => wbItem($this->owner, 'Old shampoo', 10_000, 8_000),
            'soap' => wbItem($this->owner, 'Old soap', 5_000, 4_000),
            'rice' => wbItem($this->owner, 'Basmati rice', 9_000, 50_000),
            'sugar' => wbItem($this->owner, 'Loose sugar', 4_000, 3_000),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }

    // Found under the business's row-level security, so outside it too.
    [$this->shampooId, $this->soapId] = $this->context->run($this->tenant, fn (): array => [wbVariant($this->shampoo)->id, wbVariant($this->soap)->id]);
});

function wbItem(User $admin, string $name, int $cost, int $price): Item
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
    ], ['sku' => null, 'options' => [], 'mrp_paise' => $price, 'sale_price_paise' => $price, 'cost_paise' => $cost]);
}

function wbVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

/** A stock adjustment of $item on $date: units out ('damage') or in ('found'). */
function wbAdjust(User $actor, Branch $branch, string $reason, Item $item, string $quantity, string $date): Voucher
{
    return app(StockAdjustments::class)->post($actor, $branch, (string) Str::uuid7(), $reason, null, $date, false, [
        ['variant_id' => wbVariant($item)->id, 'quantity' => $quantity, 'pack_id' => null, 'rate' => null],
    ], false);
}

/** @param list<array{0: Item, 1: string}> $lines item and NRV in rupees */
function wbDown(User $actor, Branch $branch, string $asOn, array $lines): StockWriteDown
{
    return app(StockWriteDowns::class)->post($actor, $branch, (string) Str::uuid7(), $asOn, 'Season over: selling below cost', null, '10', array_map(
        fn (array $line): array => ['variant_id' => wbVariant($line[0])->id, 'nrv' => $line[1]],
        $lines,
    ));
}

/** @param list<array{0: Item, 1: string}> $lines item and NRV in rupees */
function wbBack(User $actor, Branch $branch, string $asOn, array $lines, string $reason = 'Prices back up after the season', ?string $entry = null): StockWriteDown
{
    return app(StockWriteBacks::class)->post($actor, $branch, $entry ?? (string) Str::uuid7(), $asOn, $reason, null, '10', array_map(
        fn (array $line): array => ['variant_id' => wbVariant($line[0])->id, 'nrv' => $line[1]],
        $lines,
    ));
}

/**
 * @param  list<mixed>  $rows
 * @return array<string, string>
 */
function wbRefusals(User $actor, Branch $branch, string $asOn, array $rows, string $reason = 'Prices back up', bool $back = true): array
{
    try {
        $back
            ? app(StockWriteBacks::class)->post($actor, $branch, (string) Str::uuid7(), $asOn, $reason, null, '10', $rows)
            : app(StockWriteDowns::class)->post($actor, $branch, (string) Str::uuid7(), $asOn, $reason, null, '10', $rows);
    } catch (FieldErrors $e) {
        return array_map(fn (array|string $messages): string => is_array($messages) ? (string) $messages[0] : $messages, $e->errors);
    }

    return [];
}

/** @return array{0: int, 1: int} quantity in thousandths and value at the branch on $day */
function wbOnHand(Branch $branch, Item $item, string $day = '2026-12-25'): array
{
    $row = app(StockLedger::class)->onHandAt([wbVariant($item)->id], [$branch], $day)[0] ?? ['quantity' => 0, 'value_paise' => 0];

    return [$row['quantity'], $row['value_paise']];
}

/** @return list<array{0: string, 1: int, 2: int}> */
function wbLines(Voucher $voucher): array
{
    return $voucher->lines()->with('account:id,system_key')->get()
        ->map(fn (VoucherLine $line): array => [(string) $line->account->system_key, $line->debit_paise, $line->credit_paise])->all();
}

/** @return list<array{0: string, 1: string, 2: int}> */
function wbMoves(Voucher $voucher): array
{
    return $voucher->stockMoves()->get()->map(fn (StockMove $move): array => [$move->variant_id, $move->quantity, $move->value_paise])->all();
}

/** Staging's shampoo: 10 at ₹100, written down on 22 Dec to ₹68.57, then 4 out today. */
function wbShampoo(object $test): StockWriteDown
{
    app(OpeningStock::class)->post($test->owner, $test->gwalior, (string) Str::uuid7(), [
        ['variant_id' => $test->shampooId, 'quantity' => '10', 'pack_id' => null, 'rate' => '100'],
    ]);
    $down = wbDown($test->owner, $test->gwalior, '2026-12-22', [[$test->shampoo, '68.57']]);
    wbAdjust($test->owner, $test->gwalior, 'damage', $test->shampoo, '4', '2026-12-25');

    return $down;
}

it('offers what a write-down left, writes it back on a backdated day, and takes the departed units’ share to cost of goods sold today', function () {
    $this->context->run($this->tenant, function () {
        $down = wbShampoo($this);

        // Only the shampoo has a write-down; rice never had one.
        $offer = app(StockWriteBacks::class)->offer($this->owner, $this->gwalior, '2026-12-23', null, '10');
        expect($offer['more'])->toBeFalse()
            ->and($offer['lines'])->toHaveCount(1)
            ->and($offer['lines'][0])->toMatchArray([
                'variant_id' => $this->shampooId,
                'item' => 'Old shampoo',
                'held_on_date' => '10',
                'held_now' => '6',
                'value_on_date_paise' => 68_570,
                'left_paise' => 31_430,
                'selling_price_paise' => 7_619,
                'selling_cost_paise' => 762,
                'offered_nrv_paise' => 6_857,
            ]);

        // NRV ₹80 on 23 Dec: 10 × ₹80 less ₹685.70 is ₹114.30 back.
        $run = wbBack($this->owner, $this->gwalior, '2026-12-23', [[$this->shampoo, '80']]);
        $voucher = $run->voucher;
        $correction = $run->correctionVoucher;

        expect($run->kind)->toBe('write_back')
            ->and($voucher->kind)->toBe('stock_write_back')
            ->and($voucher->number)->toBe('WB/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-12-23')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-23')
            ->and($voucher->narration)->toBe('Prices back up after the season')
            ->and($voucher->total_paise)->toBe(11_430)
            ->and(wbLines($voucher))->toBe([['stock', 11_430, 0], ['stock_nrv_written_down', 0, 11_430]])
            ->and(wbMoves($voucher))->toBe([[$this->shampooId, '0.000', 11_430]]);

        // 4 of the 10 have left since, at ₹68.57: 4/10 of ₹114.30 goes to cost of goods sold.
        expect($correction?->number)->toBe('WB/26-27/00002')
            ->and($correction?->kind)->toBe('stock_write_back')
            ->and($correction?->document_date->toDateString())->toBe('2026-12-25')
            ->and($correction?->narration)->toBe('Write-back WB/26-27/00001: the share of units that left after 23 Dec 2026, taken to cost of goods sold')
            ->and($correction?->total_paise)->toBe(4_572)
            ->and(wbLines($correction))->toBe([['cost_of_goods_sold', 4_572, 0], ['stock', 0, 4_572]])
            ->and(wbMoves($correction))->toBe([[$this->shampooId, '0.000', -4_572]]);

        // On the day: 10 at ₹80. Now: the 6 left at ₹80, ₹480.
        expect(wbOnHand($this->gwalior, $this->shampoo, '2026-12-23'))->toBe([10_000, 80_000])
            ->and(wbOnHand($this->gwalior, $this->shampoo))->toBe([6_000, 48_000]);

        // One stored line, linked to the write-down's line.
        $line = StockWriteDownLine::query()->where('write_down_id', $run->id)->sole();
        expect([$line->held_on_date, $line->held_now, $line->value_on_date_paise, $line->nrv_paise, $line->amount_paise, $line->corrected_paise])
            ->toBe(['10.000', '6.000', 68_570, 8_000, 11_430, 4_572])
            ->and($line->writes_back_line_id)->toBe(StockWriteDownLine::query()->where('write_down_id', $down->id)->sole()->id);

        expect(json_decode((string) DB::table('audit_log')->where('action', 'stock.written_back')->sole()->new_values, true))
            ->toMatchArray([
                'branch' => 'Gwalior',
                'as_on' => '2026-12-23',
                'reason' => 'Prices back up after the season',
                'lines' => 1,
                'amount_paise' => 11_430,
                'corrected_paise' => 4_572,
                'voucher' => 'WB/26-27/00001',
                'correction_voucher' => 'WB/26-27/00002',
                'writes_back' => ['WD/26-27/00001'],
            ]);
    });
});

it('writes back no more than is left, so stock above its cost at NRV goes back to its cost, and nothing more after', function () {
    $this->context->run($this->tenant, function () {
        wbShampoo($this);
        wbBack($this->owner, $this->gwalior, '2026-12-23', [[$this->shampoo, '80']]);

        // Left: 6/10 of ₹314.30, less 6/10 of ₹114.30: ₹120.
        expect(app(StockWriteBacks::class)->offer($this->owner, $this->gwalior, '2026-12-25', null, '10')['lines'][0]['left_paise'])->toBe(12_000);

        // NRV ₹120 is above the cost of ₹100: 6 × ₹120 less ₹480 would be ₹240, held back to ₹120.
        $run = wbBack($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '120']]);

        expect($run->voucher->number)->toBe('WB/26-27/00003')
            ->and($run->voucher->total_paise)->toBe(12_000)
            ->and($run->correction_voucher_id)->toBeNull()
            ->and(wbOnHand($this->gwalior, $this->shampoo))->toBe([6_000, 60_000]);

        // Back at ₹100 a piece: nothing is offered, and nothing more is written back.
        expect(app(StockWriteBacks::class)->offer($this->owner, $this->gwalior, '2026-12-25', null, '10')['lines'])->toBe([])
            ->and(wbRefusals($this->owner, $this->gwalior, '2026-12-25', [['variant_id' => $this->shampooId, 'nrv' => '130']]))
            ->toBe(['lines.0.variant_id' => 'Nothing is left of this item’s write-downs to write back on that day.']);
    });
});

it('follows weighted average for stock that came in after the write-down: it never writes back above cost', function () {
    $this->context->run($this->tenant, function () {
        app(OpeningStock::class)->post($this->owner, $this->gwalior, (string) Str::uuid7(), [
            ['variant_id' => $this->shampooId, 'quantity' => '10', 'pack_id' => null, 'rate' => '100'],
        ]);
        wbDown($this->owner, $this->gwalior, '2026-12-22', [[$this->shampoo, '68.57']]);
        // 10 more come in at the average of ₹68.57, then 15 of the 20 go out.
        wbAdjust($this->owner, $this->gwalior, 'found', $this->shampoo, '10', '2026-12-23');
        wbAdjust($this->owner, $this->gwalior, 'damage', $this->shampoo, '15', '2026-12-24');
        expect(wbOnHand($this->gwalior, $this->shampoo))->toBe([5_000, 34_285]);

        // A quarter of the write-down is still in the 5 held: ₹78.57, not 5/10 of it.
        $run = wbBack($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '120']]);

        expect($run->voucher->total_paise)->toBe(7_857)
            // ₹1,685.70 for the 20 that came in, a quarter of it, to the paisa.
            ->and(wbOnHand($this->gwalior, $this->shampoo))->toBe([5_000, 42_142]);
    });
});

it('offers a write-down made today at the NRV the prices give, and refuses an NRV not above the value', function () {
    $this->context->run($this->tenant, function () {
        app(OpeningStock::class)->post($this->owner, $this->gwalior, (string) Str::uuid7(), [
            ['variant_id' => $this->soapId, 'quantity' => '5', 'pack_id' => null, 'rate' => '50'],
        ]);
        wbDown($this->owner, $this->gwalior, '2026-12-25', [[$this->soap, '30']]);

        // ₹40 with 5% GST is ₹38.10, less 10%: ₹34.29. 5 × ₹34.29 less ₹150 is ₹21.45.
        $offer = app(StockWriteBacks::class)->offer($this->owner, $this->gwalior, '2026-12-25', null, '10');
        expect($offer['lines'][0])->toMatchArray(['variant_id' => $this->soapId, 'value_on_date_paise' => 15_000, 'left_paise' => 10_000, 'offered_nrv_paise' => 3_429]);

        expect(wbRefusals($this->owner, $this->gwalior, '2026-12-25', [['variant_id' => $this->soapId, 'nrv' => '30']]))
            ->toBe(['lines.0.nrv' => 'This isn’t above its value of ₹30 / pc on that day, so there is nothing to write back.']);

        expect(wbBack($this->owner, $this->gwalior, '2026-12-25', [[$this->soap, '34.29']])->voucher->total_paise)->toBe(2_145);
    });
});

it('refuses what has no write-down, stock not held, a run without a reason or dated ahead, and any run dated before a later one', function () {
    $this->context->run($this->tenant, function () {
        wbShampoo($this);
        app(OpeningStock::class)->post($this->owner, $this->gwalior, (string) Str::uuid7(), [
            ['variant_id' => wbVariant($this->rice)->id, 'quantity' => '5', 'pack_id' => null, 'rate' => '90'],
        ]);
        $row = fn (Item $item, string $nrv): array => ['variant_id' => wbVariant($item)->id, 'nrv' => $nrv];

        expect(wbRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->rice, '95')]))
            ->toBe(['lines.0.variant_id' => 'Nothing is left of this item’s write-downs to write back on that day.'])
            ->and(wbRefusals($this->owner, $this->gwalior, '2026-12-25', [$row($this->sugar, '10')]))
            ->toBe(['lines.0.variant_id' => 'None of this item was held at the branch on that day.'])
            // Dated before the write-down: there is nothing yet to write back.
            ->and(wbRefusals($this->owner, $this->gwalior, '2026-12-21', [$row($this->shampoo, '80')]))
            ->toBe(['lines.0.variant_id' => 'This item was written down or back on 22 Dec 2026. Date this run on that day or later.'])
            ->and(wbRefusals($this->owner, $this->gwalior, '2026-12-26', [$row($this->shampoo, '80')], reason: '  '))
            ->toBe(['reason' => 'Say why the stock is being written back.', 'as_on' => 'A write-back can’t be dated after today.']);

        wbBack($this->owner, $this->gwalior, '2026-12-23', [[$this->shampoo, '80']]);

        // After the write-back of 23 Dec, neither a write-back nor a write-down dated before it.
        $later = 'This item was written down or back on 23 Dec 2026. Date this run on that day or later.';
        expect(wbRefusals($this->owner, $this->gwalior, '2026-12-22', [$row($this->shampoo, '90')]))
            ->toBe(['lines.0.variant_id' => $later])
            ->and(wbRefusals($this->owner, $this->gwalior, '2026-12-22', [$row($this->shampoo, '50')], back: false))
            ->toBe(['lines.0.variant_id' => $later]);

        expect(StockWriteDown::query()->where('kind', 'write_back')->count())->toBe(1);
    });
});

it('posts a run once, never reverses one, and keeps it to those who adjust stock and see its cost', function () {
    $this->context->run($this->tenant, function () {
        wbShampoo($this);
        $entry = (string) Str::uuid7();

        $first = wbBack($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '75']], entry: $entry);
        $again = wbBack($this->owner, $this->gwalior, '2026-12-25', [[$this->shampoo, '75']], entry: $entry);
        expect($again->id)->toBe($first->id)
            ->and(Voucher::query()->where('kind', 'stock_write_back')->count())->toBe(1);

        expect(fn () => app(PostingService::class)->reverse($this->owner, $first->voucher, '2026-12-25', 'Typed the wrong NRV'))
            ->toThrow(InvalidArgumentException::class, 'A write-back isn’t reversed. If the value has fallen again, write the stock down to net realisable value.');

        $rows = [['variant_id' => $this->shampooId, 'nrv' => '78']];
        expect(fn () => wbRefusals($this->blind, $this->gwalior, '2026-12-25', $rows))
            ->toThrow(AuthorizationException::class, 'Writing stock back needs')
            ->and(fn () => wbRefusals($this->viewer, $this->gwalior, '2026-12-25', $rows))
            ->toThrow(AuthorizationException::class)
            ->and(fn () => app(StockWriteBacks::class)->offer($this->blind, $this->gwalior, '2026-12-25', null, null))
            ->toThrow(AuthorizationException::class)
            ->and(app(StockWriteBacks::class)->may($this->blind, $this->gwalior))->toBeFalse()
            ->and(app(StockWriteBacks::class)->may($this->owner, $this->gwalior))->toBeTrue();
    });
});

it('links a write-back and its write-down both ways on their pages and vouchers, and labels each correction', function () {
    [$down, $back] = $this->context->run($this->tenant, function (): array {
        $down = wbShampoo($this);

        return [$down, wbBack($this->owner, $this->gwalior, '2026-12-23', [[$this->shampoo, '80']])];
    });

    assertMaxQueries(30, fn () => $this->actingAs($this->owner)->get(route('stock-write-downs.show', $back->id)))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stock/write-down')
            ->where('run.kind', 'write_back')
            ->where('run.voucher.number', 'WB/26-27/00001')
            ->where('run.correction.number', 'WB/26-27/00002')
            ->where('run.linked', [['id' => $down->id, 'number' => 'WD/26-27/00001', 'as_on' => '2026-12-22']])
            ->where('run.lines.0.writes_back', ['id' => $down->id, 'number' => 'WD/26-27/00001'])
            ->where('run.lines.0.amount_paise', 11_430)
            ->where('run.lines.0.corrected_paise', 4_572));

    $this->actingAs($this->owner)->get(route('stock-write-downs.show', $down->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('run.kind', 'write_down')
            ->where('run.linked', [['id' => $back->id, 'number' => 'WB/26-27/00001', 'as_on' => '2026-12-23']])
            ->where('run.lines.0.writes_back', null));

    $this->actingAs($this->owner)->get(route('vouchers.show', $back->voucher_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.kind', 'stock_write_back')
            ->where('voucher.write_down.kind', 'write_back')
            ->where('voucher.write_down.reason', 'Prices back up after the season')
            ->where('voucher.write_down.linked', [['id' => $down->voucher_id, 'number' => 'WD/26-27/00001']])
            ->where('voucher.stock.0.value_only', 'up')
            ->where('canReverse', false));

    $this->actingAs($this->owner)->get(route('vouchers.show', (string) $back->correction_voucher_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.kind', 'stock_write_back_correction')
            ->where('voucher.write_down.is_correction', true)
            ->where('voucher.stock.0.value_only', 'down')
            ->where('canReverse', false));

    $this->actingAs($this->owner)->get(route('vouchers.show', $down->voucher_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.write_down.linked', [['id' => $back->voucher_id, 'number' => 'WB/26-27/00001']]));

    // The vouchers list and the stock ledger name each kind as it is.
    $book = $this->actingAs($this->owner)->get(route('vouchers.index'))->viewData('page')['props']['book'];
    $kinds = array_column($book['vouchers'], 'kind', 'number');
    expect($kinds['WD/26-27/00001'])->toBe('stock_write_down')
        ->and($kinds['WB/26-27/00001'])->toBe('stock_write_back')
        ->and($kinds['WB/26-27/00002'])->toBe('stock_write_back_correction');

    $statement = $this->actingAs($this->owner)
        ->get(route('stock.ledger', ['variant' => $this->shampooId, 'branch' => $this->gwalior->id, 'from' => '2026-12-01', 'to' => '2026-12-25']))
        ->viewData('page')['props']['statement'];
    expect(array_map(fn (array $line): array => [$line['number'], $line['kind'], $line['value_only'], $line['value_paise'], $line['value_balance_paise']], $statement['lines']))
        ->toBe([
            ['WD/26-27/00001', 'stock_write_down', 'down', -31_430, 68_570],
            ['WB/26-27/00001', 'stock_write_back', 'up', 11_430, 80_000],
            // Posted before the write-back, at ₹68.57 a piece.
            ['SA/26-27/00001', 'stock_adjustment', null, -27_428, 52_572],
            ['WB/26-27/00002', 'stock_write_back_correction', 'down', -4_572, 48_000],
        ]);
});

it('offers lines by a partial reload, posts the form, and keeps both to those who may write back', function () {
    $this->context->run($this->tenant, fn () => wbShampoo($this));

    $this->actingAs($this->owner)->get(route('stock-write-backs.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stock/write-back-form')
            ->where('branchId', $this->gwalior->id)
            ->where('today', '2026-12-25')
            ->where('recent', [])
            ->missing('offer'));

    $version = $this->actingAs($this->owner)->get(route('stock-write-backs.create'))->viewData('page')['version'];
    assertMaxQueries(30, fn () => $this->actingAs($this->owner)->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'stock/write-back-form',
        'X-Inertia-Partial-Data' => 'offer',
    ])->get(route('stock-write-backs.create', ['branch' => $this->gwalior->id, 'as_on' => '2026-12-25', 'cost_basis' => 'percent', 'cost' => '10'])))
        ->assertOk()
        ->assertJsonPath('props.offer.lines.0.item', 'Old shampoo')
        ->assertJsonPath('props.offer.lines.0.left_paise', 18_858)
        ->assertJsonPath('props.offer.refused', null);
    // The partial reload's headers would stay on the requests below.
    $this->flushHeaders();

    $entry = (string) Str::uuid7();
    $form = [
        'branch_id' => $this->gwalior->id,
        'entry_id' => $entry,
        'as_on' => '2026-12-25',
        'reason' => 'Prices back up after the season',
        'cost_basis' => 'percent',
        'cost' => '10',
        'lines' => [['variant_id' => $this->shampooId, 'nrv' => '75']],
    ];

    $this->actingAs($this->blind)->get(route('stock-write-backs.create'))
        ->assertInertia(fn (Assert $page) => $page->where('branches', [])->where('branchId', null));
    $this->actingAs($this->blind)->post(route('stock-write-backs.store'), $form)->assertSessionHasErrors('write_back');
    $this->actingAs($this->viewer)->post(route('stock-write-backs.store'), $form)->assertForbidden();

    $shown = route('stock-write-backs.create', ['branch' => $this->gwalior->id, 'as_on' => '2026-12-25', 'cost_basis' => 'percent', 'cost' => '10']);
    $this->actingAs($this->owner)->from($shown)->post(route('stock-write-backs.store'), [...$form, 'lines' => [['variant_id' => $this->shampooId, 'nrv' => '60']]])
        ->assertSessionHasErrors('lines.0.nrv')
        ->assertRedirect($shown);

    $this->actingAs($this->owner)->post(route('stock-write-backs.store'), $form)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('stock-write-downs.show', $entry));

    $this->actingAs($this->owner)->get(route('stock-write-backs.create'))
        ->assertInertia(fn (Assert $page) => $page->where('recent.0.voucher', 'WB/26-27/00001'));
});

it('returns every refusal at once: the reason, the day and each line together, from the form too', function () {
    $this->context->run($this->tenant, function () {
        app(OpeningStock::class)->post($this->owner, $this->gwalior, (string) Str::uuid7(), [
            ['variant_id' => $this->soapId, 'quantity' => '5', 'pack_id' => null, 'rate' => '50'],
            ['variant_id' => wbVariant($this->rice)->id, 'quantity' => '5', 'pack_id' => null, 'rate' => '90'],
        ]);
        wbDown($this->owner, $this->gwalior, '2026-12-25', [[$this->soap, '30']]);
        $rows = [['variant_id' => $this->soapId, 'nrv' => '30'], ['variant_id' => wbVariant($this->rice)->id, 'nrv' => '95']];

        // No reason, the soap not above its value, and the rice never written down.
        expect(wbRefusals($this->owner, $this->gwalior, '2026-12-25', $rows, reason: ''))->toBe([
            'reason' => 'Say why the stock is being written back.',
            'lines.0.nrv' => 'This isn’t above its value of ₹30 / pc on that day, so there is nothing to write back.',
            'lines.1.variant_id' => 'Nothing is left of this item’s write-downs to write back on that day.',
        ]);
    });

    $this->actingAs($this->owner)->post(route('stock-write-backs.store'), [
        'branch_id' => $this->gwalior->id,
        'entry_id' => (string) Str::uuid7(),
        'as_on' => '2026-12-25',
        'reason' => '',
        'cost_basis' => 'percent',
        'cost' => '10',
        'lines' => [['variant_id' => $this->soapId, 'nrv' => '30']],
    ])->assertSessionHasErrors(['reason', 'lines.0.nrv']);

    expect($this->context->run($this->tenant, fn (): int => StockWriteDown::query()->where('kind', 'write_back')->count()))->toBe(0);
});
