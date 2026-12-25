<?php

declare(strict_types=1);

use App\Authorization\TenantAccess;
use App\Business\CompanyService;
use App\Devices\CounterService;
use App\Items\ItemService;
use App\Models\Counter;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Party;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Parties\PartyService;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The web counter at /counter (ADR 0035, W1): who sees the button and the
 * page, which counters they may bill at, finding things to sell, and the
 * bill's figures from the S1 builder, with nothing saved. Expected tax is
 * worked out from the rules: CGST and SGST each net × 9 ÷ 118 for a price
 * of ₹100 that includes 18%, half up to the paisa.
 */

const WEB_COUNTER_HSN_CODES = ['3305', '3306'];

beforeEach(function () {
    $library = DB::connection(HsnImport::CONNECTION)->table('hsn_codes');
    $library->insertOrIgnore([
        ['code' => '3305', 'kind' => 'hsn', 'description' => 'PREPARATIONS FOR USE ON THE HAIR', 'chapter' => '33', 'heading' => '3305', 'subheading' => null],
        ['code' => '3306', 'kind' => 'hsn', 'description' => 'PREPARATIONS FOR ORAL OR DENTAL HYGIENE', 'chapter' => '33', 'heading' => '3306', 'subheading' => null],
    ]);

    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));

    $this->tenant = tenantWithRoles('Web counter shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->cashier = User::factory()->create(['name' => 'Ravi Cashier']);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        // Shifts (ADR 0042) have their own tests: here documents are saved outside them.
        app(SettingsService::class)->set($this->owner, 'shifts.required', null, false);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'gstin' => wcGstin('27AAACA1234A1Z'), 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Pune', 'PUN');
        $counters = app(CounterService::class);
        $web = $counters->create($this->owner, $branch, 'Web 1', 'W1', Counter::KIND_WEB);
        $otherWeb = $counters->create($this->owner, $branch, 'Web 2', 'W2', Counter::KIND_WEB);
        $device = $counters->create($this->owner, $branch, 'Till 1', 'T1');
        $shampoo = wcItem($this->owner, 'Herbal shampoo', 'gst_18', 10_000, '3305', null, '8901234567890');
        $paste = wcItem($this->owner, 'Mint toothpaste', 'gst_18', 5_000, '3306', 'PASTE-1', null);
        $powder = wcItem($this->owner, 'Tooth powder', 'exempt', 2_000, '3306', 'POWDER-1', null);
        wcCashierAt($this->cashier, $web);

        return compact('company', 'branch', 'web', 'otherWeb', 'device', 'shampoo', 'paste', 'powder');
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

    DB::connection(HsnImport::CONNECTION)->table('hsn_codes')->whereIn('code', WEB_COUNTER_HSN_CODES)->delete();
});

function wcGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function wcItem(User $admin, string $name, string $rate, int $sale, string $hsn, ?string $sku, ?string $barcode): Item
{
    return app(ItemService::class)->create($admin, [
        'name' => $name,
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => $hsn,
        'tax_rate_id' => TaxRate::query()->where('system_key', $rate)->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => $sku, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => $sale, 'cost_paise' => null], $barcode);
}

function wcVariant(Item $item): string
{
    return app(TenantContext::class)->run(test()->tenant, fn (): string => ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole()->id);
}

/** The Cashier role at one counter only, as an Admin would give it. */
function wcCashierAt(User $user, Counter $counter): void
{
    $membership = Membership::query()->firstOrCreate(['user_id' => $user->id]);
    MembershipRole::query()->create([
        'membership_id' => $membership->id,
        'role_id' => Role::query()->where('system_key', 'cashier')->sole()->id,
        'branch_id' => $counter->branch_id,
        'counter_id' => $counter->id,
    ]);
    app(TenantAccess::class)->forget();
}

/** @param  array<string, mixed>  $overrides */
function wcPreview(Counter $counter, array $lines, array $overrides = []): array
{
    return ['counter_id' => $counter->id, 'seq' => 7, 'lines' => $lines, 'bill_discount_basis_points' => null, 'bill_discount_paise' => null, ...$overrides];
}

function wcQueries(Closure $callback): int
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

it('shows the POS counter button only to those who may bill somewhere', function () {
    $stock = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($stock, 'inventory', $this->branch));

    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('counterButton', true));
    $this->actingAs($stock)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('counterButton', false));
});

it('refuses /counter to someone who may not bill', function () {
    $stock = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($stock, 'inventory', $this->branch));

    $this->actingAs($stock)->get(route('counter.show'))->assertForbidden();
    $this->actingAs($stock)->postJson(route('counter.preview'), wcPreview($this->web, []))->assertForbidden();
});

it('sends a Cashier from the dashboard to their counter, which opens at once', function () {
    $this->actingAs($this->cashier)->get(route('dashboard'))->assertRedirect(route('counter.show'));

    $this->actingAs($this->cashier)->get(route('counter.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('counter/index')
            ->where('backOffice', false)
            ->has('counters', 1)
            ->where('counters.0.id', $this->web->id)
            ->where('till.id', $this->web->id)
            ->where('till.code', 'W1')
            ->where('till.max_discount_basis_points', 500)
            ->where('till.receipt.gstin', $this->company->gstin)
            ->where('till.receipt.state_code', '27')
            ->where('till.receipt.address', '')
            ->where('till.receipt.signatory', '')
            ->where('till.today', '2026-12-10'));
});

it('prints the signatory name set for the company, or the branch’s own', function () {
    $this->context->run($this->tenant, fn () => app(SettingsService::class)->set($this->owner, 'business.signatory_name', $this->company, 'Asha Verma'));

    $this->actingAs($this->cashier)->get(route('counter.show'))
        ->assertInertia(fn (Assert $page) => $page->where('till.receipt.signatory', 'Asha Verma'));

    $this->context->run($this->tenant, fn () => app(SettingsService::class)->set($this->owner, 'business.signatory_name', $this->branch, 'Ravi Kumar'));

    $this->actingAs($this->cashier)->get(route('counter.show'))
        ->assertInertia(fn (Assert $page) => $page->where('till.receipt.signatory', 'Ravi Kumar'));
});

it('lets an Admin choose among the web counters, never a counter app\'s', function () {
    $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();

    $this->actingAs($this->owner)->get(route('counter.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('backOffice', true)
            ->where('till', null)
            ->has('counters', 2)
            ->where('counters.0.name', 'Web 1')
            ->where('counters.1.name', 'Web 2'));

    $this->actingAs($this->owner)->get(route('counter.show', ['counter' => $this->otherWeb->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.id', $this->otherWeb->id));

    // A device counter is never offered, nor billed at from the browser.
    $this->actingAs($this->owner)->get(route('counter.show', ['counter' => $this->device->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till', null));
    $this->actingAs($this->owner)->postJson(route('counter.preview'), wcPreview($this->device, []))->assertForbidden();
});

it('keeps a Cashier to the counters their role covers', function () {
    $this->actingAs($this->cashier)->getJson(route('counter.items', ['counter' => $this->otherWeb->id, 'q' => 'shampoo']))->assertForbidden();
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->otherWeb, []))->assertForbidden();
});

it('finds things to sell by barcode, by SKU, and by name', function () {
    $this->actingAs($this->cashier)->getJson(route('counter.items', ['counter' => $this->web->id, 'q' => '8901234567890']))
        ->assertOk()
        ->assertJsonPath('exact', true)
        ->assertJsonCount(1, 'matches')
        ->assertJsonPath('matches.0.variant_id', wcVariant($this->shampoo))
        ->assertJsonPath('matches.0.unit', 'pcs');

    $this->actingAs($this->cashier)->getJson(route('counter.items', ['counter' => $this->web->id, 'q' => 'PASTE-1']))
        ->assertJsonPath('exact', true)
        ->assertJsonPath('matches.0.name', 'Mint toothpaste');

    $found = $this->actingAs($this->cashier)->getJson(route('counter.items', ['counter' => $this->web->id, 'q' => 'mint']))
        ->assertJsonPath('exact', false)
        ->json('matches');
    expect(array_column($found, 'name'))->toBe(['Mint toothpaste'])
        // Never a cost or margin at the counter.
        ->and(array_keys($found[0]))->toBe(['variant_id', 'name', 'sku', 'unit', 'per_unit', 'decimals', 'pack_id', 'packs']);
});

it('works out the bill from the builder, dated today, and saves nothing', function () {
    $invoices = fn (): int => $this->context->run($this->tenant, fn () => DB::table('sales_invoices')->count());
    $before = $invoices();

    $answer = $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [
        ['variant_id' => wcVariant($this->shampoo), 'quantity' => '2', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null],
    ]))->assertOk();

    // ₹200 including 18%: each half 20000 × 9 ÷ 118 = 1525.42 → 1525.
    $answer->assertJsonPath('seq', 7)
        ->assertJsonPath('bill.date', '2026-12-10')
        ->assertJsonPath('bill.place_of_supply.code', '27')
        ->assertJsonPath('bill.inter_state', false)
        ->assertJsonPath('bill.lines.0.hsn', '3305')
        ->assertJsonPath('bill.lines.0.quantity', '2')
        ->assertJsonPath('bill.lines.0.price_paise', 10_000)
        ->assertJsonPath('bill.lines.0.rate', '18')
        ->assertJsonPath('bill.totals.cgst_paise', 1525)
        ->assertJsonPath('bill.totals.sgst_paise', 1525)
        ->assertJsonPath('bill.totals.taxable_paise', 16_950)
        ->assertJsonPath('bill.totals.total_paise', 20_000)
        ->assertJsonPath('bill.tax_summary.0.taxable_paise', 16_950)
        ->assertJsonPath('bill.document_kind', 'tax_invoice')
        ->assertJsonPath('bill.lines.0.tax_kind', 'taxable')
        ->assertJsonPath('bill.lines.0.unit', 'pcs')
        ->assertJsonPath('bill.lines.0.per_unit', 'pc');

    expect($invoices())->toBe($before);
});

it('answers an empty bill with nothing, and refuses by field what a save would refuse', function () {
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [], ['seq' => 3]))
        ->assertOk()
        ->assertExactJson(['seq' => 3, 'bill' => null]);

    // The Cashier's limit is 5%; 10% on the line is beyond it.
    $refused = $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [
        ['variant_id' => wcVariant($this->shampoo), 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => 1_000, 'discount_paise' => null],
    ], ['seq' => 9]))->assertUnprocessable();

    expect($refused->json('seq'))->toBe(9)
        ->and(array_keys((array) $refused->json('errors')))->toContain('lines.0.discount');
});

it('works out a bill in the same number of queries however many lines it has', function () {
    $line = fn (Item $item): array => ['variant_id' => wcVariant($item), 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null];
    [$shampoo, $paste] = [$line($this->shampoo), $line($this->paste)];
    $this->actingAs($this->cashier);
    // The first request also settles the session's business: leave it out.
    $this->postJson(route('counter.preview'), wcPreview($this->web, [$shampoo]))->assertOk();

    $one = wcQueries(fn () => $this->postJson(route('counter.preview'), wcPreview($this->web, [$shampoo]))->assertOk());
    $two = wcQueries(fn () => $this->postJson(route('counter.preview'), wcPreview($this->web, [$shampoo, $paste]))->assertOk());

    expect($two)->toBe($one);
});

it('creates a web counter, which never takes a counter app', function () {
    $this->actingAs($this->owner)->post(route('devices.counters.store'), ['branch_id' => $this->branch->id, 'name' => 'Web 3', 'kind' => 'web'])
        ->assertSessionHasNoErrors();
    $created = $this->context->run($this->tenant, fn () => Counter::query()->where('name', 'Web 3')->sole());
    expect($created->kind)->toBe(Counter::KIND_WEB);

    $this->actingAs($this->owner)->post(route('devices.counters.store'), ['branch_id' => $this->branch->id, 'name' => 'Odd', 'kind' => 'tablet'])
        ->assertSessionHasErrors('kind');

    $this->actingAs($this->owner)->post(route('devices.codes.store', $created->id))
        ->assertSessionHasErrors(['devices' => 'This is a web counter: it bills in the browser at /counter, without a PC to sign up. For the counter app, create a counter of that kind.']);
    expect(data_get(session('inertia.flash_data'), 'enrolment'))->toBeNull();
});

it('names the document by its lines: a bill of supply, or an invoice-cum-bill of supply', function () {
    $line = fn (Item $item): array => ['variant_id' => wcVariant($item), 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null];
    [$powder, $shampoo] = [$line($this->powder), $line($this->shampoo)];

    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [$powder]))
        ->assertOk()
        ->assertJsonPath('bill.document_kind', 'bill_of_supply')
        ->assertJsonPath('bill.lines.0.tax_kind', 'exempt')
        ->assertJsonPath('bill.totals.cgst_paise', 0);

    $mixed = $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [$shampoo, $powder]))
        ->assertOk()
        ->assertJsonPath('bill.document_kind', 'invoice_cum_bill_of_supply')
        // The taxable value is only the shampoo's; the powder is exempt, apart.
        ->assertJsonPath('bill.totals.exempt_paise', 2_000)
        ->assertJsonPath('bill.totals.nil_rated_paise', 0)
        ->assertJsonPath('bill.totals.non_gst_paise', 0)
        ->assertJsonPath('bill.totals.total_paise', 12_000);
    expect(array_column((array) $mixed->json('bill.tax_summary'), 'tax_kind'))->toBe(['taxable', 'exempt'])
        ->and($mixed->json('bill.totals.taxable_paise'))->toBe($mixed->json('bill.lines.0.taxable_paise'))
        ->and($mixed->json('bill.totals.taxable_paise') + $mixed->json('bill.totals.cgst_paise') + $mixed->json('bill.totals.sgst_paise'))->toBe(10_000);
});

it('shows each counter\'s kind on Counters and devices', function () {
    $this->actingAs($this->owner)->get(route('devices.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('counters', fn ($counters) => collect($counters)->pluck('kind', 'name')->all() === ['Till 1' => 'device', 'Web 1' => 'web', 'Web 2' => 'web']));
});

it('doesn\'t bill for a business without a GSTIN', function () {
    $unregistered = $this->context->run($this->tenant, function (): Counter {
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Ravi Traders', 'gstin' => null, 'state_code' => '27']);
        $branch = $companies->createBranch($this->owner, $company, 'Nashik', 'NSK');

        return app(CounterService::class)->create($this->owner, $branch, 'Web N', 'WN', Counter::KIND_WEB);
    });
    $profile = route('business-settings.index', ['level' => 'company:'.$this->context->run($this->tenant, fn () => $unregistered->branch->company_id)], false).'#business-profile';

    $this->actingAs($this->owner)->get(route('counter.show', ['counter' => $unregistered->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('till.id', $unregistered->id)
            ->where('till.registered', false)
            ->where('profileLink', $profile));
    $this->actingAs($this->owner)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.registered', true));

    $refused = $this->actingAs($this->owner)->postJson(route('counter.preview'), wcPreview($unregistered, [
        ['variant_id' => wcVariant($this->shampoo), 'quantity' => '1', 'pack_id' => null, 'discount_basis_points' => null, 'discount_paise' => null],
    ]))->assertUnprocessable();
    expect($refused->json('errors.counter_id'))->toContain('no GSTIN');
});

it('lands a counter-only user on /counter after sign-in, whatever page was remembered', function () {
    $this->withSession(['url.intended' => route('tax-rates.index')])
        ->post(route('login'), ['email' => $this->cashier->email, 'password' => 'password'])
        ->assertRedirect(route('tax-rates.index'));

    $this->get(route('tax-rates.index'))->assertRedirect(route('counter.show'));
    $this->get(route('counter.show'))->assertOk();
    // Only the first page after sign-in is redirected.
    $this->get(route('tax-rates.index'))->assertForbidden();
});

it('sends anyone else to the dashboard when the remembered page would refuse them', function () {
    $stock = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($stock, 'inventory', $this->branch));

    $this->withSession(['url.intended' => route('people.index')])
        ->post(route('login'), ['email' => $stock->email, 'password' => 'password'])
        ->assertRedirect(route('people.index'));
    $this->get(route('people.index'))->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertOk();

    // A remembered page they may open is kept.
    auth()->logout();
    $this->flushSession();
    $this->withSession(['url.intended' => route('tax-rates.index')])
        ->post(route('login'), ['email' => $stock->email, 'password' => 'password'])
        ->assertRedirect(route('tax-rates.index'));
    $this->get(route('tax-rates.index'))->assertOk();
});

/*
 * Saving at the web counter (W2a): saved, numbered by the server in the
 * series of its document and posted in one transaction; a retry with the
 * bill's UUID returns the first invoice; whatever the preview refuses, the
 * save refuses, and a refused save keeps no number.
 */

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  list<array<string, mixed>>|null  $payments  cash for the total by default
 * @return array<string, mixed>
 */
function wcSave(Counter $counter, array $lines, ?array $payments, int $total, ?string $id = null): array
{
    return [
        'id' => $id ?? (string) Str::uuid7(),
        ...wcPreview($counter, $lines),
        'payments' => $payments ?? [['mode' => 'cash', 'amount_paise' => $total, 'tendered_paise' => null]],
    ];
}

it('saves, numbers and posts a bill, and answers a retry with the same invoice', function () {
    $lines = [['variant_id' => wcVariant($this->shampoo), 'quantity' => '2']];
    $body = wcSave($this->web, $lines, [['mode' => 'cash', 'amount_paise' => 20_000, 'tendered_paise' => 50_000]], 20_000);

    $first = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $body)->assertOk()->json('invoice');

    expect($first['id'])->toBe($body['id'])
        ->and($first['number'])->toBe('W1/2627/00001')
        ->and($first['bill']['document_kind'])->toBe('tax_invoice')
        ->and($first['bill']['totals']['total_paise'])->toBe(20_000)
        // ₹200 including 18%: CGST and SGST each 200 × 9 ÷ 118, half up.
        ->and($first['bill']['totals']['cgst_paise'])->toBe(1_525)
        ->and($first['bill']['lines'][0]['name'])->toBe('Herbal shampoo')
        ->and($first['payments'])->toBe([['mode' => 'cash', 'amount_paise' => 20_000, 'tendered_paise' => 50_000, 'credit_note_number' => null]]);

    $this->context->run($this->tenant, function () use ($body) {
        $invoice = SalesInvoice::query()->findOrFail($body['id']);
        expect($invoice->created_by)->toBe($this->cashier->id)
            ->and($invoice->counter_id)->toBe($this->web->id)
            ->and(Voucher::query()->where('source_id', $invoice->id)->where('kind', 'sale')->count())->toBe(1);
    });

    // A double-click, or a save whose answer was lost: the same invoice.
    $again = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $body)->assertOk()->json('invoice');
    expect($again)->toBe($first);

    $next = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, $lines, null, 20_000))->assertOk();
    expect($next->json('invoice.number'))->toBe('W1/2627/00002');
    $this->context->run($this->tenant, fn () => expect(SalesInvoice::query()->count())->toBe(2));
});

it('numbers a bill of supply in its own series, and an invoice-cum-bill of supply in the invoice series', function () {
    $powder = ['variant_id' => wcVariant($this->powder), 'quantity' => '1'];
    $shampoo = ['variant_id' => wcVariant($this->shampoo), 'quantity' => '1'];

    $supply = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [$powder], null, 2_000))->assertOk();
    $mixed = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [$shampoo, $powder], null, 12_000))->assertOk();

    expect($supply->json('invoice.number'))->toBe('W1/B2627/0001')
        ->and($supply->json('invoice.bill.document_kind'))->toBe('bill_of_supply')
        ->and($mixed->json('invoice.number'))->toBe('W1/2627/00001')
        ->and($mixed->json('invoice.bill.document_kind'))->toBe('invoice_cum_bill_of_supply');
});

it('refuses what the preview refuses, and payments that don\'t add up, keeping no number', function () {
    $shampoo = wcVariant($this->shampoo);

    // The Cashier's limit is 5%; 10% on the line is beyond it.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [['variant_id' => $shampoo, 'quantity' => '1', 'discount_basis_points' => 1_000]], null, 9_000))
        ->assertUnprocessable()->assertJsonStructure(['errors' => ['lines.0.discount']]);
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [['variant_id' => $shampoo, 'quantity' => '1']], [['mode' => 'cash', 'amount_paise' => 9_000, 'tendered_paise' => null]], 9_000))
        ->assertUnprocessable()->assertJsonPath('errors.payments', 'The payments come to ₹90, but the bill is ₹100. They must match exactly.');
    // Credit needs the bill's customer.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [['variant_id' => $shampoo, 'quantity' => '1']], [['mode' => 'credit', 'amount_paise' => 10_000, 'tendered_paise' => null]], 10_000))
        ->assertUnprocessable()->assertJsonPath('errors.payments', 'Choose the customer to sell on credit.');

    $this->context->run($this->tenant, fn () => expect(SalesInvoice::query()->count())->toBe(0));

    // No number was used up by the refusals.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [['variant_id' => $shampoo, 'quantity' => '1']], null, 10_000))
        ->assertOk()->assertJsonPath('invoice.number', 'W1/2627/00001');
});

it('refuses a bill\'s UUID saved by someone else or at another counter', function () {
    $owner = $this->owner;
    $lines = [['variant_id' => wcVariant($this->shampoo), 'quantity' => '1']];
    $body = wcSave($this->web, $lines, null, 10_000);
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $body)->assertOk();

    $this->actingAs($owner)->postJson(route('counter.invoices.store'), $body)
        ->assertUnprocessable()->assertJsonPath('errors.id', 'This bill was saved by someone else or at another counter. Start a new bill.');
    $this->actingAs($owner)->postJson(route('counter.invoices.store'), [...wcSave($this->otherWeb, $lines, null, 10_000), 'id' => $body['id']])
        ->assertUnprocessable()->assertJsonPath('errors.id', 'This bill was saved by someone else or at another counter. Start a new bill.');
});

it('saves only at a counter the user may bill at, and not for a business without a GSTIN', function () {
    $lines = [['variant_id' => wcVariant($this->shampoo), 'quantity' => '1']];

    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->otherWeb, $lines, null, 10_000))->assertForbidden();
    $this->actingAs($this->owner)->postJson(route('counter.invoices.store'), wcSave($this->device, $lines, null, 10_000))->assertForbidden();

    $this->context->run($this->tenant, fn () => DB::table('companies')->where('id', $this->company->id)->update(['gstin' => null]));
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, $lines, null, 10_000))
        ->assertUnprocessable()->assertJsonStructure(['errors' => ['counter_id']]);
});

it('makes the UPI QR for the amount from the counter\'s UPI ID, or none without one', function () {
    $this->actingAs($this->cashier)->getJson(route('counter.upi-qr', ['counter' => $this->web->id, 'amount_paise' => 12_345]))
        ->assertOk()->assertExactJson(['qr' => null]);
    $this->actingAs($this->cashier)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.upi_id', ''));

    $this->context->run($this->tenant, fn () => app(SettingsService::class)->set($this->owner, 'billing.upi_id', $this->branch, 'asha@okbank'));
    $answer = $this->actingAs($this->cashier)->getJson(route('counter.upi-qr', ['counter' => $this->web->id, 'amount_paise' => 12_345]))->assertOk();

    expect($answer->json('upi_id'))->toBe('asha@okbank')
        ->and($answer->json('qr'))->toStartWith('data:image/svg+xml;base64,')
        ->and(base64_decode(substr((string) $answer->json('qr'), strlen('data:image/svg+xml;base64,'))))->toContain('<svg');
    $this->actingAs($this->cashier)->get(route('counter.show', ['counter' => $this->web->id]))
        ->assertInertia(fn (Assert $page) => $page->where('till.upi_id', 'asha@okbank'));

    // A UPI ID is checked when it is set.
    $this->context->run($this->tenant, fn () => expect(fn () => app(SettingsService::class)->set($this->owner, 'billing.upi_id', $this->branch, 'not an id'))->toThrow(InvalidArgumentException::class));
    $this->actingAs($this->cashier)->getJson(route('counter.upi-qr', ['counter' => $this->otherWeb->id, 'amount_paise' => 100]))->assertForbidden();
});

/*
 * W2a-2: the customer picker, credit within the limit, a registered
 * buyer's bill, Rule 46(f)'s buyer details, the voucher's narration and
 * its lines named by their split.
 */

function wcCustomer(User $owner, string $name, ?string $gstin = null, ?string $phone = null, ?int $creditLimit = null, bool $supplierOnly = false): Party
{
    return app(PartyService::class)->create($owner, [
        'name' => $name,
        'is_customer' => ! $supplierOnly,
        'is_supplier' => $supplierOnly,
        'registration_type' => $gstin !== null ? 'regular' : ($supplierOnly ? 'unregistered' : 'consumer'),
        'gstin' => $gstin,
        'phone' => $phone,
        'credit_limit_paise' => $creditLimit,
    ]);
}

it('finds customers by phone or GSTIN exactly, with the phone masked for a Cashier', function () {
    $gstin = wcGstin('27AAAPP1234C1Z');
    $this->context->run($this->tenant, function () use ($gstin) {
        wcCustomer($this->owner, 'Patel Traders', $gstin, '9812345621');
        wcCustomer($this->owner, 'Meena Joshi', phone: '9812345621');
        wcCustomer($this->owner, 'Only a supplier', phone: '9812345621', supplierOnly: true);
    });
    $url = fn (string $q, ?Counter $counter = null): string => route('counter.customers', ['counter' => ($counter ?? $this->web)->id, 'q' => $q]);

    $byPhone = $this->actingAs($this->cashier)->getJson($url('98123 45621'))->assertOk();
    expect(collect($byPhone->json('customers'))->pluck('name')->sort()->values()->all())->toBe(['Meena Joshi', 'Patel Traders'])
        ->and(collect($byPhone->json('customers'))->pluck('phone')->unique()->values()->all())->toBe(['98xxxxxx21']);

    $this->actingAs($this->cashier)->getJson($url(strtolower($gstin)))->assertOk()
        ->assertJsonCount(1, 'customers')
        ->assertJsonPath('customers.0.name', 'Patel Traders')
        ->assertJsonPath('customers.0.gstin', $gstin)
        ->assertJsonPath('customers.0.state', ['code' => '27', 'name' => 'Maharashtra']);

    // Those who manage customers see the whole number.
    $this->actingAs($this->owner)->getJson($url('9812345621'))->assertOk()->assertJsonPath('customers.0.phone', '98123 45621');

    // Not by name, and only at a counter the user bills at.
    $this->actingAs($this->cashier)->getJson($url('Patel'))->assertUnprocessable()
        ->assertJsonPath('errors.q', 'Type a 10-digit phone number or a 15-character GSTIN.');
    $this->actingAs($this->cashier)->getJson($url('9812345621', $this->otherWeb))->assertForbidden();
});

it('bills a registered customer on credit within their limit, posts it with a narration, and names its lines by their split', function () {
    $gstin = wcGstin('27AAAPP1234C1Z');
    $trader = $this->context->run($this->tenant, fn () => wcCustomer($this->owner, 'Patel Traders', $gstin, creditLimit: 15_000));
    $shampoo = wcVariant($this->shampoo);
    $credit = fn (int $paise): array => [['mode' => 'credit', 'amount_paise' => $paise, 'tendered_paise' => null]];
    $store = fn (array $lines, int $paise): array => [...wcSave($this->web, $lines, $credit($paise), $paise), 'party_id' => $trader->id];

    // A registered buyer's bill never mixes exempt items with taxable ones.
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [
        ['variant_id' => $shampoo, 'quantity' => '1'],
        ['variant_id' => wcVariant($this->powder), 'quantity' => '1'],
    ], ['party_id' => $trader->id]))->assertUnprocessable()->assertJsonPath('errors.lines', 'For a GST-registered buyer, bill exempt items separately.');

    // ₹200 on credit against a limit of ₹150.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $store([['variant_id' => $shampoo, 'quantity' => '2']], 20_000))
        ->assertUnprocessable()
        ->assertJsonPath('errors.payments', 'This bill takes Patel Traders over their credit limit of ₹150: ₹150 is left. Take the rest by another mode.');

    $saved = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $store([['variant_id' => $shampoo, 'quantity' => '1']], 10_000))
        ->assertOk()->json('invoice');

    expect($saved['number'])->toBe('W1/2627/00001')
        ->and($saved['bill']['buyer'])->toBe([
            'name' => 'Patel Traders',
            'gstin' => $gstin,
            'address' => null,
            'delivery_address' => null,
            'state' => ['code' => '27', 'name' => 'Maharashtra'],
        ])
        // A sale's payment names no credit note (only an exchange's does).
        ->and($saved['payments'])->toBe([[...$credit(10_000)[0], 'credit_note_number' => null]]);

    // ₹100 owed now: ₹50 is left.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $store([['variant_id' => wcVariant($this->paste), 'quantity' => '2']], 10_000))
        ->assertUnprocessable()
        ->assertJsonPath('errors.payments', 'This bill takes Patel Traders over their credit limit of ₹150: ₹50 is left. Take the rest by another mode.');
    // ₹50 more uses it up; with none left, the refusal says so.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $store([['variant_id' => wcVariant($this->paste), 'quantity' => '1']], 5_000))->assertOk();
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $store([['variant_id' => wcVariant($this->paste), 'quantity' => '1']], 5_000))
        ->assertUnprocessable()
        ->assertJsonPath('errors.payments', 'Patel Traders has no credit left (limit ₹150). Take the payment by another mode.');

    $voucherId = $this->context->run($this->tenant, function () use ($saved, $trader): string {
        $invoice = SalesInvoice::query()->findOrFail($saved['id']);
        $voucher = Voucher::query()->where('source_id', $invoice->id)->sole();

        expect($invoice->party_id)->toBe($trader->id)
            ->and($invoice->buyer_state_code)->toBe('27')
            ->and($invoice->delivery_address)->toBeNull()
            ->and($voucher->narration)->toBe('Web 1 · Credit ₹100');

        return $voucher->id;
    });

    // ₹100 including 18% to a registered buyer in the state: CGST and SGST
    // each 10000 × 9 ÷ 118 = 762.71 → 763; no cost known, so no cost lines.
    $this->actingAs($this->owner)->get(route('vouchers.show', $voucherId))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('voucher.narration', 'Web 1 · Credit ₹100')
            ->where('voucher.lines.0.split', null)
            ->where('voucher.lines.1.split', '18% · B2B · Maharashtra (27)')
            ->where('voucher.lines.1.credit_paise', 8_474)
            ->where('voucher.lines.2.split', '18%'));
});

it('asks for HSN codes on a registered buyer\'s bill', function () {
    $trader = $this->context->run($this->tenant, function () {
        DB::table('items')->where('id', $this->paste->id)->update(['hsn_code' => null]);

        return wcCustomer($this->owner, 'Patel Traders', wcGstin('27AAAPP1234C1Z'));
    });
    $paste = ['variant_id' => wcVariant($this->paste), 'quantity' => '1'];

    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [$paste], ['party_id' => $trader->id]))
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['lines.0.variant_id' => 'A bill to a GST-registered buyer needs each item’s HSN code, at least 4 digits. Set it on the item.']);
    // Without the buyer, no HSN code is asked for (turnover up to ₹5 crore).
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, [$paste]))->assertOk();
});

it('saves a bill of ₹50,000 or more to a buyer without a GSTIN only with the buyer\'s details, kept on the invoice', function () {
    $shampoo = wcVariant($this->shampoo);
    // 500 × ₹100 = ₹50,000 exactly, including tax.
    $large = [['variant_id' => $shampoo, 'quantity' => '500']];

    $refused = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, $large, null, 5_000_000))->assertUnprocessable();
    expect($refused->json('errors'))->toBe([
        'buyer.name' => 'A bill of ₹50,000 or more needs the buyer’s name.',
        'buyer.address' => 'A bill of ₹50,000 or more needs the buyer’s address.',
        'buyer.delivery_address' => 'A bill of ₹50,000 or more needs the delivery address.',
        'buyer.state_code' => 'A bill of ₹50,000 or more needs the buyer’s state.',
    ]);

    $buyer = ['name' => ' R.  Kumar ', 'address' => '7 Station Road, Pune', 'delivery_address' => 'Shop 4, Camp, Pune', 'state_code' => '24'];
    $saved = $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), [...wcSave($this->web, $large, null, 5_000_000), 'buyer' => $buyer])
        ->assertOk()->json('invoice');

    // For a buyer not registered, the place of supply is the state recorded
    // on the bill (IGST Act s.10(1)(ca)): Gujarat, from Maharashtra, so IGST.
    // 18% backed out of ₹50,000: ₹42,372.88 taxable, ₹7,627.12 IGST.
    expect($saved['number'])->toBe('W1/2627/00001')
        ->and($saved['bill']['place_of_supply'])->toBe(['code' => '24', 'name' => 'Gujarat'])
        ->and($saved['bill']['inter_state'])->toBeTrue()
        ->and([$saved['bill']['totals']['taxable_paise'], $saved['bill']['totals']['igst_paise'], $saved['bill']['totals']['cgst_paise'], $saved['bill']['totals']['total_paise']])
        ->toBe([4_237_288, 762_712, 0, 5_000_000])
        ->and($saved['bill']['buyer'])->toBe([
            'name' => 'R. Kumar',
            'gstin' => null,
            'address' => '7 Station Road, Pune',
            'delivery_address' => 'Shop 4, Camp, Pune',
            'state' => ['code' => '24', 'name' => 'Gujarat'],
        ]);
    $this->context->run($this->tenant, function () use ($saved) {
        $invoice = SalesInvoice::query()->findOrFail($saved['id']);
        expect([$invoice->party_id, $invoice->buyer_name, $invoice->delivery_address, $invoice->buyer_state_code, $invoice->place_of_supply])
            ->toBe([null, 'R. Kumar', 'Shop 4, Camp, Pune', '24', '24']);
    });

    // The preview takes the buyer's state alone, so the place of supply and
    // the tax show as the state is chosen; the shop's own state stays CGST
    // and SGST.
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, $large, ['buyer' => ['state_code' => '24']]))
        ->assertOk()->assertJsonPath('bill.place_of_supply.code', '24')->assertJsonPath('bill.inter_state', true);
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, $large, ['buyer' => ['state_code' => '27']]))
        ->assertOk()->assertJsonPath('bill.inter_state', false);

    // Below ₹50,000 no details are asked for; a state must be one.
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), wcSave($this->web, [['variant_id' => $shampoo, 'quantity' => '499']], null, 4_990_000))->assertOk();
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, $large, ['buyer' => ['state_code' => '00']]))
        ->assertUnprocessable()->assertJsonPath('errors', ['buyer.state_code' => 'Choose the buyer’s state from the list.']);
    // Foreign Country is a place of supply only, never a typed buyer's state.
    $this->actingAs($this->cashier)->postJson(route('counter.preview'), wcPreview($this->web, $large, ['buyer' => ['state_code' => '96']]))
        ->assertUnprocessable()->assertJsonPath('errors', ['buyer.state_code' => 'Choose the buyer’s state from the list.']);
});

it('takes cash up to ₹1,99,999 on one bill and refuses ₹2,00,000, alone or in a split (old IT Act s.269ST)', function () {
    [$under, $at, $buyer] = $this->context->run($this->tenant, fn (): array => [
        wcItem($this->owner, 'Silver tray', 'exempt', 19_999_900, '3306', 'TRAY-1', null),
        wcItem($this->owner, 'Silver bowl', 'exempt', 20_000_000, '3306', 'BOWL-1', null),
        wcCustomer($this->owner, 'Patel Traders', wcGstin('23AAAPP1234C1Z')),
    ]);
    $bill = fn (Item $item, array $payments): array => [
        ...wcSave($this->web, [['variant_id' => wcVariant($item), 'quantity' => '1']], $payments, 0),
        'party_id' => $buyer->id,
    ];
    $cash = fn (int $paise): array => ['mode' => 'cash', 'amount_paise' => $paise, 'tendered_paise' => null];

    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $bill($under, [$cash(19_999_900)]))->assertOk();
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $bill($at, [$cash(20_000_000)]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.payments', 'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.');
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $bill($at, [$cash(10_000_000), $cash(10_000_000)]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.payments', 'Cash of ₹2,00,000 or more can’t be taken from one person. Take the rest by UPI or card.');
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $bill($at, [$cash(19_999_900), ['mode' => 'card', 'amount_paise' => 100, 'tendered_paise' => null]]))
        ->assertOk();

    expect($this->context->run($this->tenant, fn (): int => SalesInvoice::query()->count()))->toBe(2);
});

/*
 * Reprints at the web counter (A1b-1, ADR 0047 §5): "Print again" on the
 * saved bill records a copy before the browser prints it. Only the user
 * who saved the bill, at that counter, may record one; the answer gives
 * the server's time for the band and how many times the bill has printed
 * (the original once, then every copy).
 */
it('records a reprint of the bill just saved, as a copy on the till\'s paper, and counts the prints', function () {
    $body = wcSave($this->web, [['variant_id' => wcVariant($this->shampoo), 'quantity' => '1']], null, 10_000);
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $body)->assertOk();
    $this->context->run($this->tenant, fn () => app(SettingsService::class)->set($this->owner, 'printing.paper', $this->web, '58mm'));

    $copy = ['counter_id' => $this->web->id, 'document' => 'invoice', 'id' => $body['id']];
    $first = $this->actingAs($this->cashier)->postJson(route('counter.copies.store'), $copy)->assertOk();
    $second = $this->postJson(route('counter.copies.store'), $copy)->assertOk();

    expect($first->json('prints'))->toBe(2)
        ->and($second->json('prints'))->toBe(3)
        ->and(CarbonImmutable::parse((string) $first->json('printed_at'))->equalTo(CarbonImmutable::now()))->toBeTrue();

    $entries = $this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'sales_invoice.copy_printed')
        ->get(['subject_id', 'actor_id', 'new_values']));
    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('subject_id')->unique()->all())->toBe([$body['id']])
        ->and($entries->pluck('actor_id')->unique()->all())->toBe([$this->cashier->id])
        ->and(json_decode((string) $entries->first()->new_values, true))->toEqual(['number' => 'W1/2627/00001', 'copy' => 'copy', 'paper' => '58mm']);
});

it('records a reprint only for the user who saved the bill, at that counter', function () {
    $body = wcSave($this->web, [['variant_id' => wcVariant($this->shampoo), 'quantity' => '1']], null, 10_000);
    $this->actingAs($this->cashier)->postJson(route('counter.invoices.store'), $body)->assertOk();

    // The owner may bill at both counters, but didn't save this bill.
    $this->actingAs($this->owner)->postJson(route('counter.copies.store'), ['counter_id' => $this->web->id, 'document' => 'invoice', 'id' => $body['id']])->assertNotFound();
    $this->actingAs($this->cashier)->postJson(route('counter.copies.store'), ['counter_id' => $this->otherWeb->id, 'document' => 'invoice', 'id' => $body['id']])->assertForbidden();
    $this->actingAs($this->cashier)->postJson(route('counter.copies.store'), ['counter_id' => $this->web->id, 'document' => 'credit_note', 'id' => $body['id']])->assertNotFound();
    $this->actingAs($this->cashier)->postJson(route('counter.copies.store'), ['counter_id' => $this->web->id, 'document' => 'receipt', 'id' => 'not-a-uuid'])
        ->assertUnprocessable()->assertJsonValidationErrors(['document', 'id']);

    expect($this->context->run($this->tenant, fn (): int => DB::table('audit_log')->where('action', 'sales_invoice.copy_printed')->count()))->toBe(0);
});
