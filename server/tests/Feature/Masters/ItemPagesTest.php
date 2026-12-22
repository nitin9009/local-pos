<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Items\ItemCatalogueService;
use App\Items\ItemService;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemVariant;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Masters → Items and Masters → Categories and brands (ADR 0028): a fixed
 * number of queries however many items, cost only for those who may see
 * it, prices typed in rupees and paise, and the page rights.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Item pages shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
});

/** Makes $count items, each with a category, a brand, a barcode and a second variant. */
function pageItems(User $admin, int $count, int $from = 0): void
{
    $items = app(ItemService::class);
    $catalogue = app(ItemCatalogueService::class);
    $category = $catalogue->createCategory($admin, 'Clothing '.$from);
    $brand = $catalogue->createBrand($admin, 'Brand '.$from);

    foreach (range($from + 1, $from + $count) as $n) {
        $item = $items->create($admin, [
            'name' => "Shirt {$n}",
            'kind' => 'goods',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => "SH-{$n}", 'options' => [], 'mrp_paise' => 99_900, 'sale_price_paise' => 89_950, 'cost_paise' => 50_000], 'CODE-'.$n);
        $items->addVariant($admin, $item, ['sku' => null, 'options' => ['Size' => 'L'], 'mrp_paise' => 99_900, 'sale_price_paise' => 89_950], ['Size' => 'M']);
    }
}

/** How many queries a request makes. */
function queriesFor(Closure $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('lists items in the same number of queries for 2 items or 12', function () {
    $this->context->run($this->tenant, fn () => pageItems($this->admin, 2));
    // The first request in a test does one-off work (session, caches): not counted.
    $this->actingAs($this->admin)->get(route('items.index'))->assertOk();
    $few = queriesFor(fn () => $this->actingAs($this->admin)->get(route('items.index'))->assertOk());
    $search = queriesFor(fn () => $this->actingAs($this->admin)->get(route('items.index', ['q' => 'CODE-1']))->assertOk());

    $this->context->run($this->tenant, fn () => pageItems($this->admin, 10, 2));
    $many = queriesFor(fn () => $this->actingAs($this->admin)->get(route('items.index'))->assertOk());

    expect($many)->toBe($few)
        ->and(queriesFor(fn () => $this->actingAs($this->admin)->get(route('items.index', ['q' => 'CODE-1']))->assertOk()))->toBe($search);

    $response = assertMaxQueries(30, fn () => $this->actingAs($this->admin)->get(route('items.index')));
    $response->assertInertia(fn (Assert $page) => $page
        ->component('masters/items')
        ->has('items', 12)
        ->where('items.0.name', 'Shirt 12')
        ->where('items.0.category', 'Clothing 2')
        ->where('items.0.sale_price_paise', 89_950)
        ->where('items.0.cost_paise', 50_000)
        ->where('items.0.variants', 2)
        ->where('items.0.rate_today', '5%')
        // The label says the rate once: the built-in name already has it.
        ->where('items.0.tax_rate', 'GST 5%')
        ->where('next', null)
        ->where('canManage', true)
        ->where('canSeeCost', true));

    // An exact barcode finds its item, not every name containing it.
    $this->actingAs($this->admin)->get(route('items.index', ['q' => 'CODE-1']))
        ->assertInertia(fn (Assert $page) => $page->has('items', 1)->where('items.0.name', 'Shirt 1'));
});

it('shows one item, its variants, packs and barcodes in the same number of queries however many', function () {
    // One of everything to start with: with no packs at all, the packs'
    // units aren't queried, so the first pack adds one query, once.
    $item = $this->context->run($this->tenant, function () {
        pageItems($this->admin, 1);
        $item = Item::query()->sole();
        app(ItemService::class)->addPack($this->admin, $item, Unit::query()->where('system_key', 'box')->sole(), '10', 'both', 85_000_00);

        return $item;
    });
    $this->actingAs($this->admin)->get(route('items.edit', $item->id))->assertOk();
    $one = queriesFor(fn () => $this->actingAs($this->admin)->get(route('items.edit', $item->id))->assertOk());

    $this->context->run($this->tenant, function () use ($item) {
        foreach (['XXL', 'S', 'XL'] as $size) {
            $variant = app(ItemService::class)->addVariant($this->admin, $item, ['sku' => null, 'options' => ['Size' => $size], 'mrp_paise' => null, 'sale_price_paise' => 100]);
            app(ItemService::class)->addBarcode($this->admin, $variant, 'CODE-'.$size);
        }
        app(ItemService::class)->addPack($this->admin, $item, Unit::query()->where('system_key', 'pack')->sole(), '6', 'sale', null);
    });

    expect(queriesFor(fn () => $this->actingAs($this->admin)->get(route('items.edit', $item->id))->assertOk()))->toBe($one);

    $this->actingAs($this->admin)->get(route('items.edit', $item->id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('masters/item')
            ->where('item.name', 'Shirt 1')
            ->has('item.variants', 5)
            ->where('item.variants.0.is_default', true)
            ->where('item.variants.0.sale_price', '899.50')
            ->where('item.variants.0.cost', '500')
            ->where('item.variants.0.barcodes.0.barcode', 'CODE-1')
            ->where('item.packs.0.factor', '10')
            ->where('item.packs.0.price', '85000')
            ->has('item.packs', 2)
            ->where('canManageWholeBusiness', true));
});

it('leaves cost out of the pages for someone whose role may not see it', function () {
    $clerk = User::factory()->create();

    $this->context->run($this->tenant, function () use ($clerk) {
        pageItems($this->admin, 1);
        $role = app(RoleService::class)->create($this->admin, 'Shelf clerk', 3, Role::SCOPE_COMPANY, ['items.manage'], roleLimits(['see_cost_and_margin' => false]));
        giveRole($clerk, $role, Company::factory()->create());
    });
    $item = $this->context->run($this->tenant, fn () => Item::query()->sole());

    $this->actingAs($clerk)->get(route('items.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canSeeCost', false)
            ->missing('items.0.cost_paise'));

    $this->actingAs($clerk)->get(route('items.edit', $item->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('canSeeCost', false)
            ->missing('item.variants.0.cost'));

    // A cost sent anyway is refused, not ignored.
    $this->actingAs($clerk)->post(route('items.store'), [
        'name' => 'Socks',
        'kind' => 'goods',
        'base_unit_id' => $this->context->run($this->tenant, fn () => Unit::query()->where('system_key', 'pcs')->sole()->id),
        'tax_rate_id' => $this->context->run($this->tenant, fn () => TaxRate::query()->where('system_key', 'gst_5')->sole()->id),
        'prices_include_tax' => '1',
        'sale_price' => '99',
        'cost' => '40',
    ])->assertSessionHasErrors('items');

    $this->context->run($this->tenant, fn () => expect(Item::query()->where('name', 'Socks')->exists())->toBeFalse());
});

it('adds an item through the page, with prices in rupees and paise', function () {
    [$pcs, $gst5] = $this->context->run($this->tenant, fn () => [
        Unit::query()->where('system_key', 'pcs')->sole()->id,
        TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
    ]);
    $form = [
        'name' => 'Basmati rice 1 kg',
        'kind' => 'goods',
        'base_unit_id' => $pcs,
        'tax_rate_id' => $gst5,
        'prices_include_tax' => '1',
        'sale_price' => '₹1,249.50',
        'mrp' => '1299',
        'cost' => '980.25',
        'sku' => 'rice-bas-1',
        'barcode' => '8901030865275',
    ];

    $this->actingAs($this->admin)->post(route('items.store'), [...$form, 'sale_price' => '12.345'])->assertSessionHasErrors('sale_price');
    $this->actingAs($this->admin)->post(route('items.store'), [...$form, 'barcode' => '8901030865271'])->assertSessionHasErrors('barcode');

    $response = $this->actingAs($this->admin)->post(route('items.store'), $form)->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () use ($response) {
        $item = Item::query()->sole();
        $variant = ItemVariant::query()->sole();

        $response->assertRedirect(route('items.edit', $item->id));
        expect($variant->sale_price_paise)->toBe(124_950)
            ->and($variant->mrp_paise)->toBe(129_900)
            ->and($variant->cost_paise)->toBe(98_025)
            ->and($variant->sku)->toBe('RICE-BAS-1')
            ->and($item->prices_include_tax)->toBeTrue();
    });
});

it('keeps the item pages from those without the item permissions', function () {
    $manager = User::factory()->create();

    $this->context->run($this->tenant, fn () => giveRole($manager, 'manager', Branch::factory()->create(['company_id' => Company::factory()->create()->id])));

    // A manager may look, not change.
    $this->actingAs($manager)->get(route('items.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canManage', false));
    $this->actingAs($manager)->get(route('items.create'))->assertForbidden();
    $this->actingAs($manager)->post(route('brands.store'), ['name' => 'Nope'])->assertForbidden();
});

it('keeps categories two levels deep and names unique, and renaming for the whole business', function () {
    $inventory = User::factory()->create();

    $this->context->run($this->tenant, function () use ($inventory) {
        giveRole($inventory, 'inventory', Branch::factory()->create(['company_id' => Company::factory()->create()->id]));
        $catalogue = app(ItemCatalogueService::class);

        // Adding needs items.manage anywhere.
        $clothing = $catalogue->createCategory($inventory, '  Clothing  ');
        $shirts = $catalogue->createCategory($inventory, 'Shirts', $clothing);
        $catalogue->createCategory($inventory, 'Shirts');
        $brand = $catalogue->createBrand($inventory, 'Acme');

        expect($clothing->name)->toBe('Clothing')
            ->and(fn () => $catalogue->createCategory($inventory, 'Formal', $shirts))
            ->toThrow(InvalidArgumentException::class, 'top-level category')
            ->and(fn () => $catalogue->createCategory($inventory, 'shirts', $clothing))
            ->toThrow(InvalidArgumentException::class, 'already a category')
            ->and(fn () => $catalogue->createBrand($inventory, 'ACME'))
            ->toThrow(InvalidArgumentException::class, 'already a brand')
            // Renaming and archiving change it for everyone.
            ->and(fn () => $catalogue->renameBrand($inventory, $brand, 'Acme Ltd'))
            ->toThrow(AuthorizationException::class, 'for the whole business')
            ->and(fn () => $catalogue->archiveCategory($inventory, $clothing))
            ->toThrow(AuthorizationException::class, 'for the whole business')
            ->and(fn () => $catalogue->archiveCategory($this->admin, $clothing))
            ->toThrow(InvalidArgumentException::class, 'sub-categories first');

        $catalogue->renameBrand($this->admin, $brand, 'Acme Ltd');
        $catalogue->archiveCategory($this->admin, $shirts);
        $catalogue->archiveCategory($this->admin, $clothing);
        $catalogue->createCategory($this->admin, 'Clothing');

        expect(ItemCategory::query()->whereNull('archived_at')->pluck('name')->sort()->values()->all())->toBe(['Clothing', 'Shirts'])
            ->and(Brand::query()->sole()->name)->toBe('Acme Ltd')
            ->and(DB::table('audit_log')->where('subject_id', $brand->id)->orderBy('seq')->pluck('action')->all())->toBe(['brand.created', 'brand.changed']);
    });

    $this->actingAs($inventory)->get(route('item-categories.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('masters/item-categories')
            ->has('categories', 2)
            ->has('brands', 1)
            ->where('canManage', true)
            ->where('canManageWholeBusiness', false));
});

it('shows the item master in the Masters menu, translated', function () {
    $this->admin->forceFill(['locale' => 'hi'])->save();

    $this->actingAs($this->admin)->get(route('items.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('navigation', fn ($navigation) => collect($navigation)->contains(fn ($entry) => $entry['title'] === 'आइटम' && $entry['href'] === route('items.index', absolute: false))
            && collect($navigation)->contains(fn ($entry) => $entry['title'] === 'कैटेगरी और ब्रांड')));
});

it('shows what a barcode found: the variant or pack it scans as, with its own price', function () {
    $this->context->run($this->tenant, function () {
        $items = app(ItemService::class);
        $item = $items->create($this->admin, [
            'name' => 'Round-neck T-shirt',
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 500_00]);
        $large = $items->addVariant($this->admin, $item, ['sku' => 'TEE-L', 'options' => ['Size' => 'L'], 'mrp_paise' => null, 'sale_price_paise' => 550_00], ['Size' => 'M']);
        $box = $items->addPack($this->admin, $item, Unit::query()->where('system_key', 'box')->sole(), '10', 'both', 4_800_00);
        $items->addBarcode($this->admin, $large, '96385074', $box);
    });

    $this->actingAs($this->admin)->get(route('items.index', ['q' => '96385074']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.sale_price_paise', 500_00)
            ->where('items.0.match.is_default', false)
            ->where('items.0.match.options', ['Size' => 'L'])
            ->where('items.0.match.sale_price_paise', 550_00)
            ->where('items.0.match.pack.unit', 'Box')
            ->where('items.0.match.pack.factor', '10')
            ->where('items.0.match.pack.base_unit', 'pcs')
            ->where('items.0.match.pack.price_paise', 4_800_00));

    // A SKU finds the variant, with no pack; a name search matches nothing in particular.
    $this->actingAs($this->admin)->get(route('items.index', ['q' => 'tee-l']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('items.0.match.sku', 'TEE-L')
            ->where('items.0.match.pack', null));
    $this->actingAs($this->admin)->get(route('items.index', ['q' => 'round']))
        ->assertInertia(fn (Assert $page) => $page->where('items.0.match', null));
});

it('shows pack sizes by symbol and the item’s unit in the plural, in the reader’s language', function () {
    $item = $this->context->run($this->tenant, function () {
        $items = app(ItemService::class);
        $unit = fn (string $key): Unit => Unit::query()->where('system_key', $key)->sole();
        $rice = $items->create($this->admin, [
            'name' => 'Rice',
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => $unit('kg')->id,
            'prices_include_tax' => true,
        ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 60_00]);
        $items->addPack($this->admin, $rice, $unit('bag'), '25', 'both', null);

        return $rice;
    });

    $this->actingAs($this->admin)->get(route('items.edit', $item->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('item.base_unit.symbol', 'kg')
            ->where('item.base_unit.plural', 'Kilograms')
            ->where('item.packs.0.symbol', 'bag')
            ->where('item.packs.0.factor', '25'));

    $this->admin->forceFill(['locale' => 'hi'])->save();
    $this->actingAs($this->admin)->get(route('items.edit', $item->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('item.base_unit.symbol', 'kg')
            ->where('item.base_unit.plural', 'किलोग्राम')
            ->where('item.packs.0.symbol', 'बैग'));
});

it('says there are no active items, and links to the archived ones, only when every item is archived', function () {
    $this->context->run($this->tenant, function () {
        pageItems($this->admin, 1);
        app(ItemService::class)->archive($this->admin, Item::query()->sole());
    });

    $this->actingAs($this->admin)->get(route('items.index'))
        ->assertInertia(fn (Assert $page) => $page->has('items', 0)->where('hasArchived', true));

    // A search that finds nothing isn't "every item is archived".
    $this->actingAs($this->admin)->get(route('items.index', ['q' => 'nothing like this']))
        ->assertInertia(fn (Assert $page) => $page->has('items', 0)->where('hasArchived', false));
});

it('restores an item through the page, and lists the barcodes that stay archived', function () {
    $item = $this->context->run($this->tenant, function () {
        pageItems($this->admin, 1);
        $item = Item::query()->sole();
        app(ItemService::class)->archive($this->admin, $item);
        pageItems($this->admin, 1, 1);
        // The second item takes the first one's old barcode.
        app(ItemService::class)->addBarcode($this->admin, ItemVariant::query()->where('sku', 'SH-2')->sole(), 'CODE-1');

        return $item;
    });

    $this->actingAs($this->admin)->post(route('items.restore', $item->id))->assertSessionHasNoErrors()->assertRedirect();

    expect(data_get(session('inertia.flash_data'), 'notRestored'))->toBe(['Barcode CODE-1 is now on “Shirt 2”.']);
    $this->context->run($this->tenant, fn () => expect($item->fresh()?->archived_at)->toBeNull());

    // Archived variants and packs are listed on the item page, to restore.
    $this->actingAs($this->admin)->get(route('items.edit', $item->id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('item.archived', false)
            ->has('item.archived_variants', 0)
            ->has('item.archived_packs', 0));
});

it('restores categories under a top-level one in use, and brands whose name is free', function () {
    $this->context->run($this->tenant, function () {
        $catalogue = app(ItemCatalogueService::class);
        $clothing = $catalogue->createCategory($this->admin, 'Clothing');
        $shirts = $catalogue->createCategory($this->admin, 'Shirts', $clothing);
        $acme = $catalogue->createBrand($this->admin, 'Acme');
        $catalogue->archiveCategory($this->admin, $shirts);
        $catalogue->archiveCategory($this->admin, $clothing);
        $catalogue->archiveBrand($this->admin, $acme);
        $catalogue->createBrand($this->admin, 'ACME');

        expect(fn () => $catalogue->restoreCategory($this->admin, $shirts->fresh() ?? $shirts))
            ->toThrow(InvalidArgumentException::class, 'Restore its top-level category, “Clothing”, first.')
            ->and(fn () => $catalogue->restoreBrand($this->admin, $acme->fresh() ?? $acme))
            ->toThrow(InvalidArgumentException::class, 'already a brand');

        $catalogue->restoreCategory($this->admin, $clothing->fresh() ?? $clothing);
        $catalogue->restoreCategory($this->admin, $shirts->fresh() ?? $shirts);

        expect(ItemCategory::query()->whereNull('archived_at')->count())->toBe(2)
            ->and(DB::table('audit_log')->where('subject_id', $shirts->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['item_category.created', 'item_category.archived', 'item_category.restored'])
            ->and(fn () => $catalogue->restoreCategory($this->admin, $shirts->fresh() ?? $shirts))
            ->toThrow(InvalidArgumentException::class, 'This is in use.');
    });

    $brand = $this->context->run($this->tenant, fn () => Brand::query()->whereNotNull('archived_at')->sole());

    $this->actingAs($this->admin)->get(route('item-categories.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('archivedCategories', 0)
            ->has('archivedBrands', 1)
            ->where('archivedBrands.0.id', $brand->id));

    $this->actingAs($this->admin)->post(route('brands.restore', $brand->id))->assertSessionHasErrors('name');
});
