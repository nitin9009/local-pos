<?php

declare(strict_types=1);

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\StockDraftLine;
use App\Accounting\VoucherDraft;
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
use App\Models\StockAdjustment;
use App\Models\StockMove;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Stock\OpeningStock;
use App\Stock\StockAdjustments;
use App\Stock\StockLedger;
use App\Support\FieldErrors;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Stock adjustments (ADR 0032): stock written off with a reason, or found
 * extra in a count, valued when posted at the weighted average of what the
 * branch has on hand, else the saved cost, else a typed rate.
 *
 * Today is 10 Dec 2026; the books begin on 1 Apr 2026. Rice is counted in
 * kg at a saved cost of ₹90 a kg; soap in pieces at ₹40; loose sugar has
 * no saved cost.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Adjusting shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->keeper = User::factory()->create(['name' => 'Ravi Keeper']);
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
        // Adjusts stock, but neither sees it nor its cost.
        $counter = Role::query()->create(['name' => 'Stock counter', 'level' => 3, 'scope_type' => Role::SCOPE_BRANCH, 'limits' => roleLimits()]);
        RolePermissions::insert($counter, ['stock.adjust']);
        giveRole($this->blind, $counter->load('permissions'), $gwalior);

        return [
            'company' => $company,
            'gwalior' => $gwalior,
            'indore' => $indore,
            'rice' => saItem($this->owner, 'Basmati rice', 'kg', 9_000),
            'soap' => saItem($this->owner, 'Neem soap', 'pcs', 4_000),
            'sugar' => saItem($this->owner, 'Loose sugar', 'kg', null),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }
});

function saItem(User $admin, string $name, string $unit, ?int $cost): Item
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
    ], ['sku' => null, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => $cost]);
}

function saVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

/** @return array{variant_id: string, quantity: string, pack_id: null, rate: string|null} */
function saRow(Item $item, string $quantity, ?string $rate = null): array
{
    return ['variant_id' => saVariant($item)->id, 'quantity' => $quantity, 'pack_id' => null, 'rate' => $rate];
}

function saAccount(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->sole();
}

/** @param list<array<string, mixed>> $rows */
function saOpening(User $actor, Branch $branch, array $rows): Voucher
{
    return app(OpeningStock::class)->post($actor, $branch, (string) Str::uuid7(), $rows);
}

/** @param list<array<string, mixed>> $rows */
function saAdjust(User $actor, Branch $branch, string $reason, array $rows, string $date = '2026-12-10', ?string $note = null, bool $firstOpenDay = false, ?string $entry = null, bool $belowZero = false): Voucher
{
    return app(StockAdjustments::class)->post($actor, $branch, $entry ?? (string) Str::uuid7(), $reason, $note, $date, $firstOpenDay, $rows, $belowZero);
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, string> the refusals, by field
 */
function saRefusals(User $actor, Branch $branch, string $reason, array $rows, string $date = '2026-12-10', ?string $note = null): array
{
    try {
        saAdjust($actor, $branch, $reason, $rows, $date, $note);
    } catch (FieldErrors $e) {
        return array_map(fn (array|string $messages): string => is_array($messages) ? (string) $messages[0] : $messages, $e->errors);
    }

    return [];
}

/** @return array{quantity: int, value_paise: int} what the branch has of the item today */
function saOnHand(Branch $branch, Item $item): array
{
    $row = app(StockLedger::class)->onHandAt([saVariant($item)->id], [$branch], '2026-12-10')[0] ?? ['quantity' => 0, 'value_paise' => 0];

    return ['quantity' => $row['quantity'], 'value_paise' => $row['value_paise']];
}

it('writes stock off at the weighted average, Dr Stock written off, Cr Stock, with its reason, audited', function () {
    $this->context->run($this->tenant, function () {
        // 10 kg at ₹80 and 5 kg at ₹95: 15 kg worth ₹1,275, ₹85 a kg on average.
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10', '80'), saRow($this->rice, '5', '95')]);

        $voucher = saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '3')], note: 'Rats got into two sacks');

        expect($voucher->kind)->toBe('stock_adjustment')
            ->and($voucher->number)->toBe('SA/26-27/00001')
            ->and($voucher->document_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->posting_date->toDateString())->toBe('2026-12-10')
            ->and($voucher->reported_late)->toBeFalse()
            ->and($voucher->narration)->toBe('Rats got into two sacks')
            ->and($voucher->total_paise)->toBe(25_500)
            ->and($voucher->lines()->get()->map(fn (VoucherLine $line): array => [$line->account_id, $line->debit_paise, $line->credit_paise])->all())
            ->toBe([
                [saAccount($this->company, 'stock_written_off')->id, 25_500, 0],
                [saAccount($this->company, 'stock')->id, 0, 25_500],
            ])
            ->and($voucher->stockMoves()->get()->map(fn (StockMove $move): array => [$move->variant_id, $move->quantity, $move->value_paise])->all())
            ->toBe([[saVariant($this->rice)->id, '-3.000', -25_500]])
            ->and(saOnHand($this->gwalior, $this->rice))->toBe(['quantity' => 12_000, 'value_paise' => 102_000]);

        $adjustment = StockAdjustment::query()->sole();
        expect($adjustment->id)->not->toBe($voucher->id)
            ->and($adjustment->voucher_id)->toBe($voucher->id)
            ->and($adjustment->branch_id)->toBe($this->gwalior->id)
            ->and($adjustment->reason)->toBe('damage')
            ->and($adjustment->note)->toBe('Rats got into two sacks')
            ->and($adjustment->itc_may_need_reversal)->toBeTrue()
            ->and($adjustment->created_by)->toBe($this->keeper->id);

        $audit = DB::table('audit_log')->where('action', 'voucher.posted')->where('subject_id', $voucher->id)->sole();
        $new = json_decode((string) $audit->new_values, true);
        expect($new['meta'])->toEqual(['reason' => 'damage'])
            ->and($new['stock'][0]['entered'])->toEqual(['quantity' => '3', 'pack_id' => null, 'rate' => 'average']);
    });
});

it('rounds half up once, and takes the whole value left with the whole quantity, so no paise stay behind', function () {
    $this->context->run($this->tenant, function () {
        // 3 pieces worth ₹10.00 in all: ₹3.333… each.
        saOpening($this->keeper, $this->gwalior, [saRow($this->soap, '1', '5'), saRow($this->soap, '2', '2.50')]);

        expect(saAdjust($this->keeper, $this->gwalior, 'expiry', [saRow($this->soap, '1')])->total_paise)->toBe(333)
            ->and(saAdjust($this->keeper, $this->gwalior, 'shortage', [saRow($this->soap, '2')])->total_paise)->toBe(667)
            ->and(saOnHand($this->gwalior, $this->soap))->toBe(['quantity' => 0, 'value_paise' => 0]);

        // Later moves never revalue earlier ones.
        expect(StockMove::query()->where('variant_id', saVariant($this->soap)->id)->where('quantity', '<', 0)->orderBy('id')->pluck('value_paise')->all())
            ->toBe([-333, -667]);
    });
});

it('writes off more than is on hand, below zero, the rest at the same average, and fills the hole at its own average', function () {
    $this->context->run($this->tenant, function () {
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10')]);

        // 10 kg worth ₹900, and 2 kg more at ₹90 a kg.
        $theft = saAdjust($this->keeper, $this->gwalior, 'theft', [saRow($this->rice, '12')], belowZero: true);
        expect($theft->total_paise)->toBe(108_000)
            ->and(saOnHand($this->gwalior, $this->rice))->toBe(['quantity' => -2_000, 'value_paise' => -18_000])
            ->and(app(StockLedger::class)->belowZeroCount($this->gwalior, '2026-12-10'))->toBe(1);

        // The saved cost changed since, to ₹120 a kg: the hole is filled at
        // its own average, ₹90 a kg, so nothing is left over at nil stock,
        // and the ₹30 a kg more corrects Cost of goods sold (ADR 0040 §5).
        // Stock found is credited at the whole ₹240.
        DB::table('item_variants')->where('id', saVariant($this->rice)->id)->update(['cost_paise' => 12_000]);
        $found = saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->rice, '2')]);
        expect($found->total_paise)->toBe(24_000)
            ->and($found->lines()->get()->map(fn (VoucherLine $line): array => [$line->account_id, $line->debit_paise, $line->credit_paise])->all())
            ->toBe([
                [saAccount($this->company, 'stock')->id, 18_000, 0],
                [saAccount($this->company, 'cost_of_goods_sold')->id, 6_000, 0],
                [saAccount($this->company, 'stock_found')->id, 0, 24_000],
            ])
            ->and(StockAdjustment::query()->where('voucher_id', $found->id)->sole()->itc_may_need_reversal)->toBeFalse()
            ->and(saOnHand($this->gwalior, $this->rice))->toBe(['quantity' => 0, 'value_paise' => 0])
            ->and(app(StockLedger::class)->belowZeroCount($this->gwalior, '2026-12-10'))->toBe(0);

        // Found with stock on hand: at its average.
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '4', '100')]);
        expect(saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->rice, '1')])->total_paise)->toBe(10_000);
    });
});

it('fills a hole below zero at its average and values only the rest at the saved cost or a typed rate', function () {
    $this->context->run($this->tenant, function () {
        // 2 pieces of soap at ₹40, then 5 written off: 3 below zero, worth −₹120.
        saOpening($this->keeper, $this->gwalior, [saRow($this->soap, '2')]);
        saAdjust($this->keeper, $this->gwalior, 'shortage', [saRow($this->soap, '5')], belowZero: true);
        DB::table('item_variants')->where('id', saVariant($this->soap)->id)->update(['cost_paise' => 5_000]);

        // One piece fills a third of the hole, at its average (₹40); the ₹10
        // more it costs now corrects Cost of goods sold. Each voucher's total
        // is its debits: Stock and the correction.
        expect(saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->soap, '1')])->total_paise)->toBe(4_000 + 1_000)
            // The two left fill it, and two more go at the new saved cost.
            ->and(saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->soap, '4')])->total_paise)->toBe(8_000 + 10_000 + 2_000)
            ->and(saOnHand($this->gwalior, $this->soap))->toBe(['quantity' => 2_000, 'value_paise' => 10_000])
            // With stock on hand, a rate is refused: the average values it.
            ->and(saRefusals($this->keeper, $this->gwalior, 'found', [saRow($this->soap, '1', '45')]))
            ->toBe(['lines.0.rate' => 'This item is valued from its stock on hand or its saved cost. Leave the rate empty.']);

        // Loose sugar has no saved cost: a typed rate is needed for what is
        // beyond the hole, and may correct the cost of what filled it.
        saOpening($this->keeper, $this->gwalior, [saRow($this->sugar, '1', '40')]);
        saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->sugar, '3')], belowZero: true);
        expect(saRefusals($this->keeper, $this->gwalior, 'found', [saRow($this->sugar, '3')]))->toHaveKey('lines.0.rate')
            // 3 kg at ₹45: 2 fill the hole at its ₹40 average, ₹10 corrected; 1 more at ₹45.
            ->and(saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->sugar, '3', '45')])->total_paise)->toBe(8_000 + 4_500 + 1_000)
            ->and(saOnHand($this->gwalior, $this->sugar))->toBe(['quantity' => 1_000, 'value_paise' => 4_500]);
    });
});

it('asks a user who sees the stock to confirm a write-off that takes it below zero, and nobody else', function () {
    $this->context->run($this->tenant, function () {
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10')]);

        $tick = 'If these quantities are right, tick “I know, write it off anyway”.';
        expect(saRefusals($this->keeper, $this->gwalior, 'theft', [saRow($this->rice, '12')]))
            ->toBe(['lines.0.quantity' => 'Only 10 kg on hand: stock will go 2 kg below zero.', 'below_zero' => $tick])
            // Each line by what is left after the lines before it.
            ->and(saRefusals($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '9'), saRow($this->rice, '2'), saRow($this->soap, '1')]))
            ->toBe([
                'lines.1.quantity' => 'Only 1 kg on hand: stock will go 1 kg below zero.',
                'lines.2.quantity' => 'None on hand: stock will go 1 pc below zero.',
                'below_zero' => $tick,
            ])
            // Found stock never goes below zero.
            ->and(saRefusals($this->keeper, $this->gwalior, 'found', [saRow($this->rice, '12')]))->toBe([])
            ->and(saOnHand($this->gwalior, $this->rice)['quantity'])->toBe(22_000);

        // Not told how much there is, so never asked.
        expect(saAdjust($this->blind, $this->gwalior, 'theft', [saRow($this->soap, '1')])->total_paise)->toBe(4_000);
    });

    $post = fn (array $extra) => $this->actingAs($this->keeper)->post(route('stock-adjustments.store'), [
        'branch_id' => $this->gwalior->id,
        'entry_id' => (string) Str::uuid7(),
        'reason' => 'theft',
        'document_date' => '2026-12-10',
        'lines' => [saRowOutside($this, 'rice', '25')],
    ] + $extra);

    $post([])->assertSessionHasErrors([
        'lines.0.quantity' => 'Only 22 kg on hand: stock will go 3 kg below zero.',
        'below_zero' => 'If these quantities are right, tick “I know, write it off anyway”.',
    ]);
    $post(['below_zero' => '1'])->assertSessionHasNoErrors();
    expect($this->context->run($this->tenant, fn (): array => saOnHand($this->gwalior, $this->rice)))->toBe(['quantity' => -3_000, 'value_paise' => -27_000]);
});

it('uses the saved cost with nothing on hand, takes a typed rate only where there is neither, and only from someone who may see costs', function () {
    $this->context->run($this->tenant, function () {
        $saved = saAdjust($this->blind, $this->gwalior, 'gift_sample', [saRow($this->rice, '0.5')]);
        expect($saved->total_paise)->toBe(4_500);

        expect(saRefusals($this->blind, $this->gwalior, 'damage', [saRow($this->sugar, '1')]))
            ->toBe(['lines.0.rate' => 'There is none of this item on hand to value it by, and it has no saved cost. Ask someone who can see costs to enter its rate.'])
            ->and(saRefusals($this->keeper, $this->gwalior, 'found', [saRow($this->sugar, '1')]))
            ->toBe(['lines.0.rate' => 'There is none of this item on hand to value it by, and it has no saved cost. Enter its rate.'])
            ->and(saRefusals($this->blind, $this->gwalior, 'damage', [saRow($this->sugar, '1', '40')]))
            ->toBe(['lines.0.rate' => 'Your role doesn’t allow “Cost and margin visibility”, so the stock’s own cost is used. Leave the rate empty.'])
            // A rate isn't typed over the stock's own cost.
            ->and(saRefusals($this->keeper, $this->gwalior, 'found', [saRow($this->rice, '1', '10')]))
            ->toBe(['lines.0.rate' => 'This item is valued from its stock on hand or its saved cost. Leave the rate empty.'])
            ->and(Voucher::query()->where('kind', 'stock_adjustment')->count())->toBe(1);

        $typed = saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->sugar, '2', '42.50')]);
        expect($typed->total_paise)->toBe(8_500);
        // Now there is sugar on hand: its average, ₹42.50 a kg.
        expect(saAdjust($this->blind, $this->gwalior, 'damage', [saRow($this->sugar, '1')])->total_paise)->toBe(4_250);
    });
});

it('needs a reason, a note for “other”, a day no later than today, and posts a locked day only on the first open day', function () {
    $this->context->run($this->tenant, function () {
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10')]);

        expect(saRefusals($this->keeper, $this->gwalior, '', [saRow($this->rice, '1')]))->toBe(['reason' => 'Choose a reason.'])
            ->and(saRefusals($this->keeper, $this->gwalior, 'other', [saRow($this->rice, '1')]))->toBe(['note' => 'Say why the stock is being adjusted.'])
            ->and(saRefusals($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '1')], '2026-12-11'))->toBe(['document_date' => 'A stock adjustment can’t be dated after today.'])
            ->and(saRefusals($this->keeper, $this->gwalior, 'damage', []))->toBe(['lines' => 'Enter at least one item, and at most 500.']);

        expect(saAdjust($this->keeper, $this->gwalior, 'other', [saRow($this->rice, '1')], note: 'Spilt while weighing')->narration)->toBe('Spilt while weighing');

        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-11-30');

        expect(saRefusals($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '1')], '2026-11-15'))
            ->toBe(['document_date' => 'The books are locked on this day. Ask an Admin to unlock them, or post it on the first open day.']);

        $late = saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '1')], '2026-11-15', firstOpenDay: true);
        expect($late->document_date->toDateString())->toBe('2026-11-15')
            ->and($late->posting_date->toDateString())->toBe('2026-12-01')
            ->and($late->reported_late)->toBeTrue();
    });
});

it('posts the same entry once, and reverses an adjustment with its moves', function () {
    $this->context->run($this->tenant, function () {
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10')]);
        $entry = (string) Str::uuid7();
        $first = saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '2')], entry: $entry);
        $again = saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '2')], entry: $entry);

        expect($again->id)->toBe($first->id)
            ->and(StockAdjustment::query()->count())->toBe(1)
            ->and(saOnHand($this->gwalior, $this->rice)['quantity'])->toBe(8_000);

        app(PostingService::class)->reverse($this->accountant, $first, '2026-12-10', 'Found the sacks after all');
        expect(saOnHand($this->gwalior, $this->rice))->toBe(['quantity' => 10_000, 'value_paise' => 90_000]);
    });
});

it('needs stock.adjust at the branch, and never posts for support access', function () {
    $this->context->run($this->tenant, function () {
        expect(fn () => saAdjust($this->keeper, $this->indore, 'damage', [saRow($this->rice, '1')]))
            ->toThrow(AuthorizationException::class, 'You need the permission “Adjust and transfer stock” at this branch.')
            ->and(fn () => saAdjust($this->accountant, $this->gwalior, 'damage', [saRow($this->rice, '1')]))
            ->toThrow(AuthorizationException::class);

        $superAdmin = User::factory()->superAdmin()->create();
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        $elevation = (new SupportElevation)->forceFill(['id' => (string) Str::uuid7(), 'permissions' => ['stock.adjust']]);
        app(SupportContext::class)->start($session, [$elevation]);

        try {
            expect(fn () => saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '1')]))
                ->toThrow(AuthorizationException::class, 'Support access never posts to the books');
        } finally {
            app(SupportContext::class)->clear();
        }

        expect(Voucher::query()->count())->toBe(0)
            ->and(StockAdjustment::query()->count())->toBe(0);
    });

    $this->actingAs($this->accountant)->get(route('stock-adjustments.create'))->assertForbidden();
    $this->actingAs($this->keeper)->get(route('stock-adjustments.create', ['branch' => $this->indore->id]))->assertNotFound();
    $this->actingAs($this->blind)->get(route('stock-adjustments.index'))->assertForbidden();
    $this->actingAs($this->keeper)->post(route('stock-adjustments.store'), [
        'branch_id' => $this->indore->id,
        'entry_id' => (string) Str::uuid7(),
        'reason' => 'damage',
        'document_date' => '2026-12-10',
        'lines' => [saRowOutside($this, 'rice', '1')],
    ])->assertSessionHasErrors(['stock_adjustment']);
});

it('has books:check report stock with nothing on hand and a value left over', function () {
    $variant = $this->context->run($this->tenant, function (): string {
        saOpening($this->keeper, $this->gwalior, [saRow($this->soap, '1')]);
        $variant = saVariant($this->soap)->id;
        $godown = Godown::query()->where('branch_id', $this->gwalior->id)->where('code', 'MAIN')->sole()->id;
        // Valued some other way than AdjustmentValue: ₹15 of the ₹40 is left behind.
        app(PostingService::class)->postStockAdjustment($this->keeper, $this->gwalior,
            new VoucherDraft('stock_adjustment', 'stock_adjustment', (string) Str::uuid7(), '2026-12-10', [], stockLines: [new StockDraftLine($godown, $variant, '-1', 0)]),
            true, fn (): array => [new StockDraftLine($godown, $variant, '-1', -2_500)]);

        return $variant;
    });

    Log::spy();
    $this->artisan('books:check')
        ->expectsOutputToContain('Checked 1 company trial balance(s) in 1 business(es); 1 problem(s).')
        ->assertFailed();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'books:check found stock with nothing on hand but a value left over.'
        && $context === ['tenant_id' => $this->tenant->id, 'company_id' => $this->company->id, 'branch_id' => $this->gwalior->id, 'variant_id' => $variant, 'value_paise' => 1_500]);
});

/** A row built outside the tenant context, for a request. */
function saRowOutside(object $test, string $item, string $quantity, ?string $rate = null): array
{
    return $test->context->run($test->tenant, fn (): array => saRow($test->{$item}, $quantity, $rate));
}

/** The form's itemLookup prop, by a partial reload as $user. */
function saLookup(object $test, User $user, string $search): TestResponse
{
    $version = $test->actingAs($user)->get(route('stock-adjustments.create'))->viewData('page')['version'];

    $response = $test->actingAs($user)->withHeaders([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'stock/adjustment-form',
        'X-Inertia-Partial-Data' => 'itemLookup',
    ])->get(route('stock-adjustments.create', ['item_search' => $search]));
    $test->flushHeaders();

    return $response;
}

it('shows the form with the reasons, and finds goods with their stock and how they would be valued', function () {
    $this->context->run($this->tenant, fn () => saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10', '80')]));

    $this->actingAs($this->keeper)->get(route('stock-adjustments.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('stock/adjustment-form')
            ->where('book.branch_id', $this->gwalior->id)
            ->where('book.godown', 'Main godown')
            ->where('book.today', '2026-12-10')
            ->where('book.locked_through', null)
            ->where('book.can_view_stock', true)
            ->has('reasons', 7)
            ->where('reasons.0', ['key' => 'damage', 'label' => 'Damaged', 'out' => true, 'itc' => true])
            ->where('reasons.6', ['key' => 'found', 'label' => 'Found extra in a count', 'out' => false, 'itc' => false])
            ->where('canSeeCost', true)
            ->missing('itemLookup'));

    // The partial reload alone: the search, its variants and packs, and their stock in one query.
    $version = $this->actingAs($this->keeper)->get(route('stock-adjustments.create'))->viewData('page')['version'];
    $response = assertMaxQueries(25, fn () => $this->actingAs($this->keeper)
        ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version, 'X-Inertia-Partial-Component' => 'stock/adjustment-form', 'X-Inertia-Partial-Data' => 'itemLookup'])
        ->get(route('stock-adjustments.create', ['item_search' => 'Basmati'])));
    $this->flushHeaders();
    expect($response->json('props.itemLookup.items.0.variants.0'))
        ->toMatchArray(['on_hand' => '10', 'average_paise' => 8_000, 'valued_by' => 'average', 'valued_by_in' => 'average', 'hole_paise' => null, 'cost_paise' => 9_000]);

    // No stock.view, no cost visibility: neither the quantity nor the cost.
    expect(saLookup($this, $this->blind, 'Basmati')->json('props.itemLookup.items.0.variants.0'))
        ->toMatchArray(['on_hand' => null, 'average_paise' => null, 'valued_by' => 'average', 'cost_paise' => null])
        ->and(saLookup($this, $this->blind, 'Loose sugar')->json('props.itemLookup.items.0.variants.0'))
        ->toMatchArray(['on_hand' => null, 'valued_by' => null, 'valued_by_in' => null, 'has_cost' => false]);

    // Soap written off with none on hand: 2 pieces below zero, worth −₹80.
    // Found soap fills that at its own average; the hole's value only to
    // someone who sees both the stock and its cost.
    $this->context->run($this->tenant, fn () => saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->soap, '2')], belowZero: true));
    expect(saLookup($this, $this->keeper, 'Neem soap')->json('props.itemLookup.items.0.variants.0'))
        ->toMatchArray(['on_hand' => '-2', 'average_paise' => null, 'valued_by' => 'saved', 'valued_by_in' => 'below_zero', 'hole_paise' => 8_000])
        ->and(saLookup($this, $this->blind, 'Neem soap')->json('props.itemLookup.items.0.variants.0'))
        ->toMatchArray(['on_hand' => null, 'valued_by_in' => 'below_zero', 'hole_paise' => null]);
});

it('saves from the form, says so, and posts in the same number of queries however many lines', function () {
    $this->context->run($this->tenant, fn () => saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '100')]));

    $count = function (int $lines): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->keeper)->post(route('stock-adjustments.store'), [
            'branch_id' => $this->gwalior->id,
            'entry_id' => (string) Str::uuid7(),
            'reason' => 'shortage',
            'document_date' => '2026-12-10',
            'lines' => array_fill(0, $lines, saRowOutside($this, 'rice', '1')),
        ])->assertSessionHasNoErrors()->assertRedirect(route('stock-adjustments.create', ['branch' => $this->gwalior->id]));
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    // The first voucher of the series sets up its numbering: one query, once.
    $count(1);
    expect($count(2))->toBe($count(8));

    $this->actingAs($this->keeper)->post(route('stock-adjustments.store'), [
        'branch_id' => $this->gwalior->id,
        'entry_id' => (string) Str::uuid7(),
        'reason' => 'other',
        'document_date' => '2026-12-10',
        'lines' => [saRowOutside($this, 'rice', '1.2345')],
    ])->assertSessionHasErrors(['note', 'lines.0.quantity']);
});

it('lists the branch’s adjustments with their lines, reasons and who posted them, and what was written off and found', function () {
    $this->context->run($this->tenant, function () {
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10'), saRow($this->soap, '5')]);
        saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '1'), saRow($this->soap, '2')], '2026-12-01');
        saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->soap, '1')], '2026-12-05');
        $reversed = saAdjust($this->keeper, $this->gwalior, 'theft', [saRow($this->rice, '3')], '2026-12-08');
        app(PostingService::class)->reverse($this->accountant, $reversed, '2026-12-08', 'Not stolen after all');
    });

    $riceVariant = $this->context->run($this->tenant, fn (): string => saVariant($this->rice)->id);
    $response = assertMaxQueries(30, fn () => $this->actingAs($this->keeper)->get(route('stock-adjustments.index')));
    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('stock/adjustments')
        ->where('list.from', '2026-04-01')
        ->where('list.to', '2026-12-10')
        ->has('list.rows', 3)
        ->where('list.rows.0.reason', 'theft')
        ->where('list.rows.0.reversed', true)
        ->where('list.rows.1.reason_label', 'Found extra in a count')
        ->where('list.rows.2.number', 'SA/26-27/00001')
        ->where('list.rows.2.who', 'Ravi Keeper')
        ->where('list.rows.2.itc', true)
        ->where('list.rows.2.value_paise', 17_000)
        ->has('list.rows.2.lines', 2)
        ->where('list.rows.2.lines.0.variant_id', $riceVariant)
        ->where('list.rows.2.lines.0.item', 'Basmati rice')
        ->where('list.rows.2.lines.0.unit', 'kg')
        ->where('list.rows.2.lines.0.quantity', '-1')
        ->where('list.rows.2.lines.0.value_paise', -9_000)
        ->where('list.rows.2.lines.1.item', 'Neem soap')
        ->where('list.rows.2.lines.1.quantity', '-2')
        ->where('list.rows.2.lines.1.value_paise', -8_000)
        // The reversed theft is left out of what was written off.
        ->where('list.totals', ['written_off_paise' => 17_000, 'found_paise' => 4_000])
        ->where('canAdjust', true));

    $this->actingAs($this->keeper)->get(route('stock-adjustments.index', ['reason' => 'found']))
        ->assertInertia(fn (Assert $page) => $page->has('list.rows', 1)->where('list.totals', ['written_off_paise' => 0, 'found_paise' => 4_000]));

    // Narrowed to the days asked for.
    $this->actingAs($this->keeper)->get(route('stock-adjustments.index', ['from' => '2026-12-06']))
        ->assertInertia(fn (Assert $page) => $page->has('list.rows', 1)->where('list.next', null));
});

it('shows a stock adjustment’s reason on its voucher, with the input tax credit notice for goods written off', function () {
    [$damage, $found] = $this->context->run($this->tenant, function (): array {
        saOpening($this->keeper, $this->gwalior, [saRow($this->rice, '10')]);

        return [
            saAdjust($this->keeper, $this->gwalior, 'damage', [saRow($this->rice, '1')], note: 'Wet sack'),
            saAdjust($this->keeper, $this->gwalior, 'found', [saRow($this->rice, '1')]),
        ];
    });

    $this->actingAs($this->accountant)->get(route('vouchers.show', $damage->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.kind', 'stock_adjustment')
            ->where('voucher.adjustment', ['reason' => 'Damaged', 'note' => 'Wet sack', 'itc' => true])
            ->where('voucher.stock.0.quantity', '-1')
            ->where('voucher.stock.0.value_paise', -9_000));

    $this->actingAs($this->accountant)->get(route('vouchers.show', $found->id))
        ->assertInertia(fn (Assert $page) => $page->where('voucher.adjustment', ['reason' => 'Found extra in a count', 'note' => null, 'itc' => false]));
});
