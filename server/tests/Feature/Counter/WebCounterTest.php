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
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Settings\Gstin;
use App\Settings\SettingsService;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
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
