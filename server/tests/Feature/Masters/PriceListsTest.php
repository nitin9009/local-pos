<?php

declare(strict_types=1);

use App\Authorization\RolePermissions;
use App\Items\ItemService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerGroup;
use App\Models\Item;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\PriceList;
use App\Models\PriceListPrice;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Parties\CustomerGroupService;
use App\Pricing\PackPrice;
use App\Pricing\PriceListReader;
use App\Pricing\PriceListService;
use App\Pricing\PriceResolver;
use App\Pricing\VariantPrice;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Price lists (ADR 0030): an optional percentage off and fixed prices per
 * variant or pack, customer groups on a list, the MRP, rights, and what
 * is audited. The price rules themselves are in
 * tests/Unit/Pricing/PriceResolverTest.php.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Price list shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->lists = app(PriceListService::class);

    // A shirt at ₹500 (MRP ₹600), and a box of 10 at ₹4,800.
    [$this->shirt, $this->box] = $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        $shirt = priceListItem($this->admin, 'Shirt');

        return [$shirt, priceListPack($this->admin, $shirt, 'box', '10', 480_000)];
    });
});

/**
 * @param  array<string, mixed>  $variant
 * @param  array<string, mixed>  $item
 */
function priceListItem(User $admin, string $name, array $variant = [], array $item = []): Item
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
        ...$item,
    ], ['sku' => null, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => 40_000, ...$variant]);
}

function priceListPack(User $admin, Item $item, string $unit, string $factor, ?int $price, string $purpose = 'both'): ItemPack
{
    return app(ItemService::class)->addPack($admin, $item, Unit::query()->where('system_key', $unit)->sole(), $factor, $purpose, $price);
}

function mainVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

/** @return array{variant_id: string, pack_id: string|null, price_paise: int|null} */
function priceRow(Item $item, ?int $paise, ?ItemPack $pack = null): array
{
    return ['variant_id' => mainVariant($item)->id, 'pack_id' => $pack?->id, 'price_paise' => $paise];
}

/** @param list<string> $permissions */
function priceListRole(string $name, array $permissions): Role
{
    $role = Role::query()->create(['name' => $name, 'level' => 3, 'scope_type' => Role::SCOPE_COMPANY, 'limits' => roleLimits()]);
    RolePermissions::insert($role, $permissions);

    return $role->load('permissions');
}

it('adds a list with an optional percentage, and refuses a bad name or percentage by field', function () {
    $this->context->run($this->tenant, function () {
        $list = $this->lists->create($this->admin, '  Whole  sale ', '7.5%', true);

        expect($list->name)->toBe('Whole sale')
            ->and($list->discount_basis_points)->toBe(750)
            ->and($list->round_to_rupee)->toBeTrue()
            ->and($list->percentOff())->toBe('7.5')
            ->and($this->lists->create($this->admin, 'Staff', null, false)->discount_basis_points)->toBeNull()
            ->and($this->lists->create($this->admin, 'Dealer', '0', false)->discount_basis_points)->toBeNull()
            ->and($this->lists->create($this->admin, 'Tiny', '0.01', false)->percentOff())->toBe('0.01');

        $refused = function (string $name, ?string $discount): array {
            try {
                $this->lists->create($this->admin, $name, $discount, false);
            } catch (FieldErrors $e) {
                return array_keys($e->errors);
            }

            return [];
        };

        expect($refused('', 'ten'))->toBe(['name', 'discount'])
            ->and($refused('WHOLE SALE', null))->toBe(['name'])
            ->and($refused('New', '100'))->toBe(['discount'])
            ->and($refused('New', '7.555'))->toBe(['discount'])
            ->and($refused('New', '-5'))->toBe(['discount']);

        $this->lists->update($this->admin, $list, 'Wholesale', '10', false);
        $entry = DB::table('audit_log')->where('subject_id', $list->id)->where('action', 'price_list.changed')->sole();
        expect(json_decode((string) $entry->old_values, true))->toMatchArray(['name' => 'Whole sale', 'discount_basis_points' => 750])
            ->and(json_decode((string) $entry->new_values, true))->toMatchArray(['name' => 'Wholesale', 'discount_basis_points' => 1000]);
    });
});

it('prices a customer’s group in two queries, then every line with none: ₹450 makes a box of 10 ₹4,500', function () {
    $this->context->run($this->tenant, function () {
        $wholesale = $this->lists->create($this->admin, 'Wholesale', '10', false);
        $this->lists->setPrices($this->admin, $wholesale, $this->shirt, [priceRow($this->shirt, 45_000)]);
        $group = app(CustomerGroupService::class)->create($this->admin, 'Shops');
        $this->lists->addGroup($this->admin, $wholesale, $group);
        $other = priceListItem($this->admin, 'Trousers');
        $reader = app(PriceListReader::class);

        $list = assertMaxQueries(2, fn () => $reader->forGroup($group->id));
        expect($list?->id)->toBe($wholesale->id);

        [$shirt, $trousers] = [VariantPrice::of(mainVariant($this->shirt)), VariantPrice::of(mainVariant($other))];
        $box = PackPrice::of($this->box->refresh());

        assertMaxQueries(0, function () use ($list, $shirt, $trousers, $box, $wholesale) {
            expect(PriceResolver::resolve($shirt, null, $list)->toArray())->toBe([
                'price_paise' => 45_000, 'source' => 'list_item_price', 'price_list_id' => $wholesale->id, 'normal_price_paise' => 50_000,
            ])
                ->and(PriceResolver::resolve($shirt, $box, $list)->toArray())->toBe([
                    'price_paise' => 450_000, 'source' => 'list_item_price_times_pack', 'price_list_id' => $wholesale->id, 'normal_price_paise' => 480_000,
                ])
                ->and(PriceResolver::resolve($trousers, null, $list)->pricePaise)->toBe(45_000)
                ->and(PriceResolver::resolve($shirt, $box)->toArray())->toBe([
                    'price_paise' => 480_000, 'source' => 'pack_price', 'price_list_id' => null, 'normal_price_paise' => 480_000,
                ]);
        });

        // No group, or a group on no list: normal prices.
        expect($reader->forGroup(null))->toBeNull()
            ->and($reader->forGroup(app(CustomerGroupService::class)->create($this->admin, 'Walk-in')->id))->toBeNull();
    });
});

it('audits each price set, changed and taken off with the old and the new, and reuses its row', function () {
    $this->context->run($this->tenant, function () {
        $list = $this->lists->create($this->admin, 'Wholesale', null, false);
        $set = fn (?int $paise): int => $this->lists->setPrices($this->admin, $list, $this->shirt, [
            priceRow($this->shirt, $paise),
            priceRow($this->shirt, 430_000, $this->box),
        ]);

        expect($set(45_000))->toBe(2)
            ->and($set(45_000))->toBe(0)
            ->and($set(44_000))->toBe(1)
            ->and($set(null))->toBe(1)
            ->and($set(null))->toBe(0)
            ->and($set(43_000))->toBe(1)
            ->and(PriceListPrice::query()->count())->toBe(2);

        $row = PriceListPrice::query()->whereNull('pack_id')->sole();
        $entries = DB::table('audit_log')->where('subject_type', 'price_list_price')->where('subject_id', $row->id)->orderBy('seq')->get();

        expect($entries->pluck('action')->all())->toBe(['price_list.price_set', 'price_list.price_changed', 'price_list.price_removed', 'price_list.price_set'])
            ->and($entries->map(fn ($entry): array => [
                json_decode((string) $entry->old_values, true)['price_paise'],
                json_decode((string) $entry->new_values, true)['price_paise'],
            ])->all())->toBe([[null, 45_000], [45_000, 44_000], [44_000, null], [null, 43_000]])
            ->and(json_decode((string) $entries[0]->new_values, true))->toMatchArray([
                'price_list_id' => $list->id,
                'variant_id' => mainVariant($this->shirt)->id,
                'pack_id' => null,
            ]);
    });
});

it('keeps a price that includes tax within the MRP, a pack’s within the MRP of what it holds', function () {
    $this->context->run($this->tenant, function () {
        $list = $this->lists->create($this->admin, 'Dealer', null, false);
        $refusals = function (Item $item, array $rows) use ($list): array {
            try {
                $this->lists->setPrices($this->admin, $list, $item, $rows);
            } catch (FieldErrors $e) {
                return $e->errors;
            }

            return [];
        };

        // All the refused rows at once, and nothing saved.
        expect($refusals($this->shirt, [priceRow($this->shirt, 60_001), priceRow($this->shirt, 600_001, $this->box)]))->toBe([
            'prices.0.price' => 'This can’t be more than the MRP, ₹600.',
            'prices.1.price' => 'This can’t be more than the MRP, ₹6000.',
        ])
            ->and(array_keys($refusals($this->shirt, [priceRow($this->shirt, 45_000), priceRow($this->shirt, 600_001, $this->box)])))->toBe(['prices.1.price'])
            ->and(PriceListPrice::query()->count())->toBe(0)
            ->and($refusals($this->shirt, [priceRow($this->shirt, 60_000), priceRow($this->shirt, 600_000, $this->box)]))->toBe([]);

        // Typed without tax: billing, which knows the tax, checks it.
        $plain = priceListItem($this->admin, 'Tool', item: ['prices_include_tax' => false]);
        expect($refusals($plain, [priceRow($plain, 60_001)]))->toBe([]);

        // Not this item's, or a pack that is only bought.
        $buying = priceListPack($this->admin, $this->shirt, 'pack', '6', null, 'purchase');
        foreach ([[priceRow($plain, 100)], [priceRow($this->shirt, 100, $buying)]] as $rows) {
            expect(fn () => $this->lists->setPrices($this->admin, $list, $this->shirt, $rows))
                ->toThrow(InvalidArgumentException::class, 'This item has changed since you opened the page.');
        }
    });
});

it('needs price_lists.manage for the whole business to change anything, and price_lists.view to look', function () {
    $list = $this->context->run($this->tenant, fn () => $this->lists->create($this->admin, 'Wholesale', null, false));
    [$manager, $companyWide, $cashier] = User::factory()->count(3)->create()->all();

    $this->context->run($this->tenant, function () use ($manager, $companyWide, $cashier, $list) {
        $company = Company::factory()->create();
        giveRole($manager, 'manager', Branch::factory()->create(['company_id' => $company->id]));
        giveRole($cashier, 'cashier');
        giveRole($companyWide, priceListRole('Pricing desk', ['price_lists.manage']), $company);
        $group = app(CustomerGroupService::class)->create($this->admin, 'Shops');

        // Held at one company: a list is for the whole business.
        foreach ([
            fn () => $this->lists->create($companyWide, 'New', null, false),
            fn () => $this->lists->update($companyWide, $list, 'New', null, false),
            fn () => $this->lists->setPrices($companyWide, $list, $this->shirt, [priceRow($this->shirt, 1)]),
            fn () => $this->lists->addGroup($companyWide, $list, $group),
            fn () => $this->lists->removeGroup($companyWide, $list, $group),
            fn () => $this->lists->archive($companyWide, $list),
            fn () => $this->lists->restore($companyWide, $list),
        ] as $change) {
            expect($change)->toThrow(AuthorizationException::class, 'for the whole business');
        }
    });

    $this->actingAs($manager)->get(route('price-lists.index'))->assertOk();
    $this->actingAs($manager)->get(route('price-lists.show', $list->id))
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($manager)->post(route('price-lists.store'), ['name' => 'New', 'round_to_rupee' => '0'])->assertForbidden();
    // The manage key includes the view key.
    $this->actingAs($companyWide)->get(route('price-lists.index'))->assertOk();
    $this->actingAs($cashier)->get(route('price-lists.index'))->assertForbidden();
    $this->actingAs($cashier)->get(route('price-lists.show', $list->id))->assertForbidden();
});

it('moves a group from list to list, and archives a list only when no group, archived or not, is on it', function () {
    $this->context->run($this->tenant, function () {
        $groups = app(CustomerGroupService::class);
        $wholesale = $this->lists->create($this->admin, 'Wholesale', '10', false);
        $dealer = $this->lists->create($this->admin, 'Dealer', '20', false);
        $shops = $groups->create($this->admin, 'Shops');
        $reader = app(PriceListReader::class);

        $this->lists->addGroup($this->admin, $wholesale, $shops);
        $this->lists->addGroup($this->admin, $dealer, $shops);
        expect($reader->forGroup($shops->id)?->id)->toBe($dealer->id)
            ->and(DB::table('audit_log')->where('subject_id', $shops->id)->where('action', 'customer_group.price_list_changed')->count())->toBe(2)
            ->and(fn () => $this->lists->removeGroup($this->admin, $wholesale, $shops))->toThrow(InvalidArgumentException::class, 'isn’t on this price list');

        // Archived, its customers still pay by the list.
        $groups->archive($this->admin, $shops);
        expect($reader->forGroup($shops->id)?->id)->toBe($dealer->id)
            ->and(fn () => $this->lists->archive($this->admin, $dealer))->toThrow(InvalidArgumentException::class, 'still use this price list: Shops.')
            ->and(fn () => $this->lists->addGroup($this->admin, $wholesale, $shops))->toThrow(FieldErrors::class, 'Choose a customer group in use.');

        $this->lists->removeGroup($this->admin, $dealer, $shops);
        $archived = $this->lists->archive($this->admin, $dealer);
        expect($reader->forGroup($shops->id))->toBeNull()
            ->and(fn () => $this->lists->setPrices($this->admin, $archived, $this->shirt, [priceRow($this->shirt, 1)]))->toThrow(InvalidArgumentException::class, 'This is archived.')
            ->and(fn () => $this->lists->addGroup($this->admin, $archived, $groups->create($this->admin, 'New')))->toThrow(InvalidArgumentException::class, 'This is archived.');

        // Its name may go to another list, which then keeps it out.
        $this->lists->update($this->admin, $wholesale, 'dealer', '10', false);
        expect(fn () => $this->lists->restore($this->admin, $archived))->toThrow(FieldErrors::class, 'already a price list with that name');
        $this->lists->update($this->admin, $wholesale, 'Wholesale', '10', false);
        expect($this->lists->restore($this->admin, $archived)->isArchived())->toBeFalse();
    });
});

it('shows each price with and without tax, its source, and cost and margin only to those who may see them', function () {
    [$list, $viewer] = $this->context->run($this->tenant, function () {
        $list = $this->lists->create($this->admin, 'Wholesale', '10', true);
        $this->lists->setPrices($this->admin, $list, $this->shirt, [priceRow($this->shirt, 41_000)]);
        $viewer = User::factory()->create();
        giveRole($viewer, priceListRole('Price reader', ['price_lists.view', 'items.view']));

        return [$list, $viewer];
    });

    // ₹410 with 5% is ₹390.48 without: below the ₹400 cost.
    $this->actingAs($this->admin)->get(route('price-lists.show', $list->id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('masters/price-list')
            ->where('list.discount', '10')
            ->where('list.round_to_rupee', true)
            ->has('items', 1)
            ->has('items.0.rows', 2)
            ->where('items.0.rows.0.fixed', '410')
            ->where('items.0.rows.0.source', 'list_item_price')
            ->where('items.0.rows.0.normal_paise', 50_000)
            ->where('items.0.rows.0.with_tax_paise', 41_000)
            ->where('items.0.rows.0.without_tax_paise', 39_048)
            ->where('items.0.rows.0.cost_paise', 40_000)
            ->where('items.0.rows.0.margin_paise', -952)
            ->where('items.0.rows.0.above_mrp', false)
            ->where('items.0.rows.1.pack.factor', '10')
            ->where('items.0.rows.1.price_paise', 410_000)
            ->where('items.0.rows.1.source', 'list_item_price_times_pack')
            ->where('items.0.rows.1.mrp_paise', 600_000)
            ->where('items.0.rows.1.cost_paise', 400_000));

    $this->actingAs($viewer)->get(route('price-lists.show', $list->id))
        ->assertInertia(fn (Assert $page) => $page
            ->missing('items.0.rows.0.cost_paise')
            ->missing('items.0.rows.0.margin_paise')
            ->where('items.0.rows.0.without_tax_paise', 39_048));

    // And on the item's own page.
    $this->actingAs($this->admin)->get(route('items.edit', $this->shirt->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('priceLists.0.name', 'Wholesale')
            ->where('priceLists.0.rows.0.price_paise', 41_000));
    $this->actingAs($viewer)->get(route('items.edit', $this->shirt->id))
        ->assertInertia(fn (Assert $page) => $page->missing('priceLists.0.rows.0.cost_paise'));
});

it('lists a price list’s items in the same number of queries for 2 or 8, with their variants and packs', function () {
    $list = $this->context->run($this->tenant, function () {
        priceListItem($this->admin, 'Trousers');

        return $this->lists->create($this->admin, 'Wholesale', '10', false);
    });
    $count = function () use ($list): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->admin)->get(route('price-lists.show', $list->id))->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    // The first request in a test does one-off work: not counted.
    $count();
    $few = $count();

    $this->context->run($this->tenant, function () use ($list) {
        foreach (range(1, 6) as $n) {
            $item = priceListItem($this->admin, "Cap {$n}");
            priceListPack($this->admin, $item, 'box', '10', null);
            $this->lists->setPrices($this->admin, $list, $item, [priceRow($item, 40_000)]);
        }
    });

    expect($count())->toBe($few);
    $this->actingAs($this->admin)->get(route('price-lists.show', $list->id))->assertInertia(fn (Assert $page) => $page->has('items', 8));

    // Only fixed prices; one item; a search.
    foreach ([['fixed' => '1', 6], ['item' => $this->shirt->id, 1], ['q' => 'trou', 1]] as $query) {
        $expected = array_pop($query);
        $this->actingAs($this->admin)->get(route('price-lists.show', [$list->id, ...$query]))
            ->assertInertia(fn (Assert $page) => $page->has('items', $expected));
    }
});

it('saves an MRP that falls below a list’s price, and names the lists', function () {
    [$list, $variant] = $this->context->run($this->tenant, function () {
        $list = $this->lists->create($this->admin, 'Wholesale', null, false);
        $this->lists->setPrices($this->admin, $list, $this->shirt, [priceRow($this->shirt, 45_000)]);
        $this->lists->create($this->admin, 'Staff', '20', false);

        return [$list, mainVariant($this->shirt)];
    });
    $save = function (string $sale, string $mrp) use ($variant): mixed {
        $this->actingAs($this->admin)
            ->put(route('items.variants.update', $variant->id), ['sale_price' => $sale, 'mrp' => $mrp])
            ->assertSessionHasNoErrors();

        return data_get(session('inertia.flash_data'), 'aboveMrp');
    };

    expect($save('400', '450'))->toBeNull();
    $above = $save('400', '420');

    expect($this->context->run($this->tenant, fn () => ItemVariant::query()->findOrFail($variant->id)->mrp_paise))->toBe(42_000)
        ->and($above)->toHaveCount(1)
        ->and($above[0])->toMatchArray(['list_id' => $list->id, 'list' => 'Wholesale', 'pack' => null, 'price_paise' => 45_000, 'mrp_paise' => 42_000]);

    // Marked on the list's page until the price is corrected.
    $this->actingAs($this->admin)->get(route('price-lists.show', $list->id))
        ->assertInertia(fn (Assert $page) => $page->where('items.0.rows.0.above_mrp', true));
});

it('adds a list and sets prices through the page, refusing by field', function () {
    $this->actingAs($this->admin)->post(route('price-lists.store'), ['name' => 'Wholesale', 'discount' => '7.5', 'round_to_rupee' => '1'])->assertRedirect();
    [$list, $variant] = $this->context->run($this->tenant, fn () => [PriceList::query()->sole(), mainVariant($this->shirt)]);
    expect($list->discount_basis_points)->toBe(750);

    $prices = fn (string $one, string $box) => $this->actingAs($this->admin)
        ->from(route('price-lists.show', $list->id))
        ->put(route('price-lists.prices.update', [$list->id, $this->shirt->id]), ['prices' => [
            ['variant_id' => $variant->id, 'pack_id' => '', 'price' => $one],
            ['variant_id' => $variant->id, 'pack_id' => $this->box->id, 'price' => $box],
        ]]);

    $prices('45.678', 'lots')->assertSessionHasErrors(['prices.0.price', 'prices.1.price']);
    $prices('450', '7000')->assertSessionHasErrors(['prices.1.price']);
    $prices('₹450', '')->assertSessionHasNoErrors()->assertRedirect(route('price-lists.show', $list->id));
    $this->context->run($this->tenant, fn () => expect(PriceListPrice::query()->sole()->price_paise)->toBe(45_000));

    // The page ends at the group: it shows the list, linked.
    $group = $this->context->run($this->tenant, fn () => app(CustomerGroupService::class)->create($this->admin, 'Shops'));
    $this->actingAs($this->admin)->post(route('price-lists.groups.store', $list->id), [])->assertSessionHasErrors('group_id');
    $this->actingAs($this->admin)->post(route('price-lists.groups.store', $list->id), ['group_id' => $group->id])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->get(route('customer-groups.index'))
        ->assertInertia(fn (Assert $page) => $page->where('groups.0.price_list.name', 'Wholesale')->where('canSeePriceLists', true));
    $this->actingAs($this->admin)->post(route('price-lists.archive', $list->id))->assertSessionHasErrors('price_list');
    $this->actingAs($this->admin)->post(route('price-lists.groups.remove', [$list->id, $group->id]))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('price-lists.archive', $list->id))->assertSessionHasNoErrors();

    $this->actingAs($this->admin)->get(route('price-lists.index'))
        ->assertInertia(fn (Assert $page) => $page->component('masters/price-lists')->has('lists', 0)->where('archivedLists.0.name', 'Wholesale'));
});

it('warns about prices just saved below cost, to those who may see it', function () {
    $bookkeeper = User::factory()->create();
    [$list, $variant] = $this->context->run($this->tenant, function () use ($bookkeeper) {
        giveRole($bookkeeper, priceListRole('Price keeper', ['price_lists.view', 'price_lists.manage']));

        return [$this->lists->create($this->admin, 'Wholesale', null, false), mainVariant($this->shirt)];
    });
    // The shirt costs ₹400. ₹410 with 5% tax leaves ₹390.48.
    $save = function (User $user, string $price) use ($list, $variant): mixed {
        $this->actingAs($user)
            ->put(route('price-lists.prices.update', [$list->id, $this->shirt->id]), ['prices' => [['variant_id' => $variant->id, 'pack_id' => '', 'price' => $price]]])
            ->assertSessionHasNoErrors();
        $warnings = data_get(session('inertia.flash_data'), 'priceWarnings');
        // As the browser does next, which takes the flash.
        $this->actingAs($user)->get(route('price-lists.show', $list->id))->assertOk();

        return $warnings;
    };

    $warnings = $save($this->admin, '410');
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toMatchArray(['item' => 'Shirt', 'pack' => null, 'price_paise' => 41_000, 'above_mrp' => false])
        // Saving it again changes nothing, so there is nothing to say.
        ->and($save($this->admin, '410'))->toBeNull()
        ->and($save($bookkeeper, '405'))->toBeNull()
        ->and($save($this->admin, '450'))->toBeNull();
});

it('never lets the runtime user delete a list or a price, and keeps one business’s lists from another', function () {
    $other = tenantWithRoles('Other shop');
    $list = $this->context->run($this->tenant, function () {
        $list = $this->lists->create($this->admin, 'Wholesale', null, false);
        $this->lists->setPrices($this->admin, $list, $this->shirt, [priceRow($this->shirt, 45_000)]);

        foreach (['price_lists', 'price_list_prices'] as $table) {
            expectSqlState('42501', fn () => DB::delete("DELETE FROM public.{$table}"));
        }

        expect(fn () => $list->delete())->toThrow(LogicException::class, 'never deleted');
        expectSqlState('23514', fn () => DB::update('UPDATE public.price_lists SET discount_basis_points = 10000'));
        expectSqlState('23514', fn () => DB::update('UPDATE public.price_list_prices SET price_paise = -1'));
        // One price per variant on a list, even past the service.
        expectSqlState('23505', fn () => (new PriceListPrice(['price_list_id' => $list->id, 'variant_id' => mainVariant($this->shirt)->id, 'price_paise' => 1]))->save());

        return $list;
    });

    $this->context->run($other, function () use ($list) {
        $group = CustomerGroup::query()->create(['name' => 'Theirs']);

        expect(PriceList::query()->count())->toBe(0)
            ->and(PriceListPrice::query()->count())->toBe(0);
        // Another business's list is out of reach, even by its ID.
        expectSqlState('23503', function () use ($group, $list) {
            $group->price_list_id = $list->id;
            $group->save();
        });
    });
});

it('gave existing businesses’ roles price_lists.view, once, audited as the system', function () {
    $roles = $this->context->run($this->tenant, function () {
        $byKey = fn (string $key): Role => Role::query()->where('system_key', $key)->sole();
        $roles = ['manager' => $byKey('manager'), 'accountant' => $byKey('accountant'), 'inventory' => $byKey('inventory'), 'cashier' => $byKey('cashier')];
        RolePermission::query()->whereIn('role_id', array_map(fn (Role $role): string => $role->id, $roles))->where('permission_key', 'price_lists.view')->delete();

        return [...$roles, 'pricing' => priceListRole('Pricing desk', ['price_lists.manage'])];
    });

    $migration = require database_path('migrations/2026_12_18_110000_grant_price_lists_view.php');
    $migration->up();
    $migration->up();

    $this->context->run($this->tenant, function () use ($roles) {
        foreach (['manager' => 1, 'accountant' => 1, 'inventory' => 1, 'cashier' => 0, 'pricing' => 1] as $name => $times) {
            $held = in_array('price_lists.view', $roles[$name]->fresh(['permissions'])?->permissionKeys() ?? [], true);
            $entries = DB::table('audit_log')->where('action', 'role.permissions_granted')->where('subject_id', $roles[$name]->id)->get();

            expect($held)->toBe($times === 1, $name)
                ->and($entries)->toHaveCount($times)
                ->and($entries->pluck('actor_type')->unique()->values()->all())->toBe($times === 1 ? ['system'] : []);
        }
    });
});

/*
 * The billing PR's acceptance tests (ADR 0030 §7), named here until then.
 */
it('names billing’s acceptance tests for price lists', function () {})->with([
    'a price above the MRP, tax included, is charged at the MRP, and the cashier sees “Price capped at MRP”',
    'the cashier’s discount limit counts only what is taken off the list price, not the list’s own saving',
    'an invoice line keeps its price’s source and list, whatever the list says later',
    'apparel priced above ₹2,625 and up to and including ₹2,950, tax included, is taxed at 18%; at ₹2,625 at 5% (Nitin’s CA to confirm)',
])->skip('the billing PR');
