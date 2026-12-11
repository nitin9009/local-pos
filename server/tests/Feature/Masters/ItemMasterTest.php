<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Items\ItemList;
use App\Items\ItemService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Settings\SettingsService;
use App\Support\FieldErrors;
use App\Tax\HsnCodes;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * The item master's rules (ADR 0028): one default variant per item, the
 * split between items.manage anywhere and for the whole business, cost
 * only for those who may see it, MRP, packs and conversions, barcodes and
 * their check digits, keyset pages, and nothing ever deleted.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Item shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
    $this->items = app(ItemService::class);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array{name: string, kind: string, category_id: string|null, brand_id: string|null, hsn_code: string|null, tax_rate_id: string, base_unit_id: string, prices_include_tax: bool}
 */
function itemData(array $overrides = []): array
{
    return [
        'name' => 'Cotton shirt',
        'kind' => 'goods',
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => null,
        'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
        'prices_include_tax' => true,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array{sku: string|null, options: array<string, string>, mrp_paise: int|null, sale_price_paise: int}
 */
function variantData(array $overrides = []): array
{
    return ['sku' => null, 'options' => [], 'mrp_paise' => 79_900, 'sale_price_paise' => 69_900, ...$overrides];
}

/** A role with items.manage at one branch: "anywhere", not the whole business. */
function branchInventory(): User
{
    $user = User::factory()->create();
    giveRole($user, 'inventory', Branch::factory()->create(['company_id' => Company::factory()->create()->id]));

    return $user;
}

it('creates an item with one default variant, audited, and its first barcode', function () {
    $this->context->run($this->tenant, function () {
        $item = $this->items->create($this->admin, itemData(), variantData(['sku' => 'shirt-001', 'cost_paise' => 40_000]), '8901030865275');
        $variant = ItemVariant::query()->where('item_id', $item->id)->sole();

        expect($variant->is_default)->toBeTrue()
            ->and($variant->sku)->toBe('SHIRT-001')
            ->and($variant->options)->toBe([])
            ->and($variant->sale_price_paise)->toBe(69_900)
            ->and($variant->cost_paise)->toBe(40_000)
            ->and(ItemBarcode::query()->where('variant_id', $variant->id)->sole()->barcode)->toBe('8901030865275')
            ->and(DB::table('audit_log')->whereIn('subject_id', [$item->id, $variant->id])->orderBy('seq')->pluck('action')->all())
            ->toBe(['item.created', 'item_variant.created']);

        // A second default for the same item is refused by the database.
        expectSqlState('23505', function () use ($item) {
            $again = new ItemVariant(['item_id' => $item->id, 'sale_price_paise' => 1]);
            $again->is_default = true;
            $again->save();
        });
    });
});

it('lets items.manage anywhere add things, and keeps prices, tax and archiving for the whole business', function () {
    $this->context->run($this->tenant, function () {
        $inventory = branchInventory();
        $item = $this->items->create($inventory, itemData(), variantData());
        $variant = ItemVariant::query()->where('item_id', $item->id)->sole();

        // Anywhere: names, SKUs, new variants, packs and barcodes.
        $this->items->update($inventory, $item, [...array_diff_key(itemData(['name' => 'Cotton shirt, half sleeve']), ['kind' => 1, 'base_unit_id' => 1])]);
        $this->items->updateVariant($inventory, $variant, variantData(['sku' => 'CS-HS']));
        $red = $this->items->addVariant($inventory, $item, variantData(['options' => ['Colour' => 'Red']]), ['Colour' => 'White']);
        $this->items->addPack($inventory, $item, Unit::query()->where('system_key', 'box')->sole(), '10', 'both', null);
        $this->items->addBarcode($inventory, $red, '96385074');

        // The whole business: a price, MRP or cost, the tax rate, HSN code or
        // "prices include tax", and archiving.
        $wholeBusiness = 'for the whole business';
        expect(fn () => $this->items->updateVariant($inventory, $variant->fresh() ?? $variant, variantData(['sku' => 'CS-HS', 'sale_price_paise' => 59_900])))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->updateVariant($inventory, $variant->fresh() ?? $variant, variantData(['sku' => 'CS-HS', 'mrp_paise' => 89_900])))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->updateVariant($inventory, $variant->fresh() ?? $variant, variantData(['sku' => 'CS-HS', 'cost_paise' => 1])))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->update($inventory, $item->fresh() ?? $item, array_diff_key(itemData(['name' => 'Cotton shirt, half sleeve', 'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_18')->sole()->id]), ['kind' => 1, 'base_unit_id' => 1])))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->update($inventory, $item->fresh() ?? $item, array_diff_key(itemData(['name' => 'Cotton shirt, half sleeve', 'prices_include_tax' => false]), ['kind' => 1, 'base_unit_id' => 1])))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->archive($inventory, $item->fresh() ?? $item))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->archiveVariant($inventory, $red))
            ->toThrow(AuthorizationException::class, $wholeBusiness)
            ->and(fn () => $this->items->changePackPrice($inventory, ItemPack::query()->where('item_id', $item->id)->sole(), 5_000))
            ->toThrow(AuthorizationException::class, $wholeBusiness);

        // The admin's role is for the whole business.
        $this->items->updateVariant($this->admin, $variant->fresh() ?? $variant, variantData(['sku' => 'CS-HS', 'sale_price_paise' => 59_900]));
        expect($variant->fresh()?->sale_price_paise)->toBe(59_900);
    });
});

it('refuses items.manage to someone without it', function () {
    $cashier = User::factory()->create();

    $this->context->run($this->tenant, function () use ($cashier) {
        giveRole($cashier, 'manager', Branch::factory()->create(['company_id' => Company::factory()->create()->id]));

        expect(fn () => $this->items->create($cashier, itemData(), variantData()))
            ->toThrow(AuthorizationException::class, 'Add and change items, variants and barcodes');
    });
});

it('accepts a cost only from someone whose role may see it', function () {
    $clerk = User::factory()->create();

    $this->context->run($this->tenant, function () use ($clerk) {
        // Custom roles apply to a company or a branch: items.manage anywhere.
        $role = app(RoleService::class)->create($this->admin, 'Stock clerk', 3, Role::SCOPE_COMPANY, ['items.manage'], roleLimits(['see_cost_and_margin' => false]));
        giveRole($clerk, $role, Company::factory()->create());

        expect(fn () => $this->items->create($clerk, itemData(), variantData(['cost_paise' => 40_000])))
            ->toThrow(AuthorizationException::class, 'cost');

        // Without a cost, fine; and the cost already there is kept.
        $item = $this->items->create($clerk, itemData(), variantData());
        $variant = ItemVariant::query()->where('item_id', $item->id)->sole();
        $this->items->updateVariant($this->admin, $variant, variantData(['cost_paise' => 40_000]));
        $this->items->updateVariant($clerk, $variant->fresh() ?? $variant, variantData(['sku' => 'NEW-SKU']));

        expect($variant->fresh()?->cost_paise)->toBe(40_000)
            ->and($variant->fresh()?->sku)->toBe('NEW-SKU');
    });
});

it('keeps the sale price within the MRP when prices include tax', function () {
    $this->context->run($this->tenant, function () {
        $tooHigh = variantData(['mrp_paise' => 50_000, 'sale_price_paise' => 50_001]);

        expect(fn () => $this->items->create($this->admin, itemData(), $tooHigh))
            ->toThrow(InvalidArgumentException::class, 'can’t be more than the MRP');

        // Without tax in the price, billing decides.
        $item = $this->items->create($this->admin, itemData(['prices_include_tax' => false]), $tooHigh);

        // And it can't then be switched on.
        expect(fn () => $this->items->update($this->admin, $item, array_diff_key(itemData(['prices_include_tax' => true]), ['kind' => 1, 'base_unit_id' => 1])))
            ->toThrow(InvalidArgumentException::class, 'can’t be more than the MRP');

        // Exactly the MRP is fine, and no MRP at all.
        $this->items->create($this->admin, itemData(['name' => 'At MRP']), variantData(['mrp_paise' => 50_000, 'sale_price_paise' => 50_000]));
        $this->items->create($this->admin, itemData(['name' => 'No MRP']), variantData(['mrp_paise' => null]));
    });
});

it('copies the prices-include-tax setting onto each new item, which keeps its own flag', function () {
    // The key has a dot in it, so not config('settings.definitions.items…').
    $definition = config('settings.definitions')['items.prices_include_tax'];
    expect($definition['default'])->toBeTrue()
        ->and($definition['scopes'])->toBe(['tenant']);

    $this->actingAs($this->admin)->get(route('items.create'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('masters/item')->where('pricesIncludeTax', true));

    $before = $this->context->run($this->tenant, function () {
        $item = $this->items->create($this->admin, itemData(), variantData());
        app(SettingsService::class)->set($this->admin, 'items.prices_include_tax', null, false);

        return $item;
    });

    $this->actingAs($this->admin)->get(route('items.create'))->assertOk()
        ->assertInertia(fn ($page) => $page->where('pricesIncludeTax', false));

    $this->context->run($this->tenant, fn () => expect($before->fresh()?->prices_include_tax)->toBeTrue());
});

it('makes packs follow a fixed conversion, in 3 decimal places', function () {
    $this->context->run($this->tenant, function () {
        $unit = fn (string $key): Unit => Unit::query()->where('system_key', $key)->sole();
        $rice = $this->items->create($this->admin, itemData(['name' => 'Rice', 'base_unit_id' => $unit('kg')->id]), variantData(['mrp_paise' => null]));
        $saffron = $this->items->create($this->admin, itemData(['name' => 'Saffron', 'base_unit_id' => $unit('g')->id]), variantData(['mrp_paise' => null]));
        $eggs = $this->items->create($this->admin, itemData(['name' => 'Eggs']), variantData(['mrp_paise' => null]));

        // 1 kg = 1000 g: a g pack of a kg item is 0.001; a kg pack of a g item 1000.
        expect(fn () => $this->items->addPack($this->admin, $rice, $unit('g'), '0.5', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'so enter 0.001');
        $this->items->addPack($this->admin, $rice, $unit('g'), '0.001', 'sale', null);
        expect(fn () => $this->items->addPack($this->admin, $saffron, $unit('kg'), '100', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'so enter 1000');
        $kgOfSaffron = $this->items->addPack($this->admin, $saffron, $unit('kg'), '1000', 'purchase', 50_000_00);
        expect($kgOfSaffron->fresh()?->factor)->toBe('1000.000');

        // 1 dozen = 12 pcs, and pieces are counted whole.
        expect(fn () => $this->items->addPack($this->admin, $eggs, $unit('dozen'), '10', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'so enter 12')
            ->and(fn () => $this->items->addPack($this->admin, $eggs, $unit('box'), '1.5', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'decimal places')
            ->and(fn () => $this->items->addPack($this->admin, $eggs, $unit('pcs'), '1', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'different unit')
            ->and(fn () => $this->items->addPack($this->admin, $rice, $unit('box'), '1.2345', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'up to 3 decimal places');
        $this->items->addPack($this->admin, $eggs, $unit('dozen'), '12', 'sale', null);
        $this->items->addPack($this->admin, $rice, $unit('box'), '25.5', 'both', null);
        expect(fn () => $this->items->addPack($this->admin, $eggs, $unit('dozen'), '12', 'purchase', null))
            ->toThrow(InvalidArgumentException::class, 'already has that pack');

        // 1 g = 0.001 kg is exact, but a conversion that isn't (1 dozen = 12
        // pcs, packed as pcs of a dozen item) can't be made in 3 places.
        $dozens = $this->items->create($this->admin, itemData(['name' => 'Bananas', 'base_unit_id' => $unit('dozen')->id]), variantData(['mrp_paise' => null]));
        expect(fn () => $this->items->addPack($this->admin, $dozens, $unit('pcs'), '0.083', 'sale', null))
            ->toThrow(InvalidArgumentException::class, 'needs more than 3 decimal places');
    });
});

it('checks barcodes, keeps them unique among active ones, and lets a pack have its own', function () {
    $this->context->run($this->tenant, function () {
        $shirt = $this->items->create($this->admin, itemData(), variantData(), '036000291452');
        $jeans = $this->items->create($this->admin, itemData(['name' => 'Jeans']), variantData());
        $shirtVariant = ItemVariant::query()->where('item_id', $shirt->id)->sole();
        $jeansVariant = ItemVariant::query()->where('item_id', $jeans->id)->sole();

        expect(fn () => $this->items->addBarcode($this->admin, $jeansVariant, '0036000291452'))
            ->toThrow(InvalidArgumentException::class, 'already on “Cotton shirt”')
            ->and(fn () => $this->items->addBarcode($this->admin, $jeansVariant, '8901030865271'))
            ->toThrow(InvalidArgumentException::class, 'EAN-13');

        // Scanned either way, UPC-A finds the shirt with =.
        $list = app(ItemList::class);
        expect($list->byBarcode('036000291452')?->variant->item_id)->toBe($shirt->id)
            ->and($list->byBarcode('0036000291452')?->variant->item_id)->toBe($shirt->id);

        // Archived, the code may go to another item.
        $this->items->archiveBarcode($this->admin, ItemBarcode::query()->where('variant_id', $shirtVariant->id)->sole());
        $this->items->addBarcode($this->admin, $jeansVariant, '036000291452');
        expect($list->byBarcode('036000291452')?->variant->item_id)->toBe($jeans->id);

        // The outer carton has its own code; another item's pack is refused.
        $box = $this->items->addPack($this->admin, $shirt, Unit::query()->where('system_key', 'box')->sole(), '20', 'both', null);
        $carton = $this->items->addBarcode($this->admin, $shirtVariant, '96385074', $box);
        expect($list->byBarcode('96385074')?->pack?->id)->toBe($box->id)
            ->and($carton->symbology)->toBe('ean8')
            ->and(fn () => $this->items->addBarcode($this->admin, $jeansVariant, 'JEANS-BOX', $box))
            ->toThrow(InvalidArgumentException::class, 'pack of this item');

        // The database holds the line too.
        expectSqlState('23505', fn () => ItemBarcode::query()->create(['variant_id' => $jeansVariant->id, 'barcode' => '96385074', 'symbology' => 'ean8']));
    });
});

it('archives an item with its barcodes, and the default variant only with its item', function () {
    $this->context->run($this->tenant, function () {
        $item = $this->items->create($this->admin, itemData(), variantData(), '96385074');
        $default = ItemVariant::query()->where('item_id', $item->id)->sole();
        $red = $this->items->addVariant($this->admin, $item, variantData(['options' => ['Colour' => 'Red']]), ['Colour' => 'White']);

        expect(fn () => $this->items->archiveVariant($this->admin, $default))
            ->toThrow(InvalidArgumentException::class, 'Archive the item instead');

        $this->items->archiveVariant($this->admin, $red);
        $this->items->archive($this->admin, $item);

        expect(ItemBarcode::query()->whereNull('archived_at')->count())->toBe(0)
            ->and(fn () => $this->items->addVariant($this->admin, $item->fresh() ?? $item, variantData(['options' => ['Size' => 'L']])))
            ->toThrow(InvalidArgumentException::class, 'This item is archived.')
            ->and(DB::table('audit_log')->where('subject_id', $item->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['item.created', 'item.archived']);
    });
});

it('refuses SKUs in use and variants without options', function () {
    $this->context->run($this->tenant, function () {
        $item = $this->items->create($this->admin, itemData(), variantData(['sku' => 'TS-01']));

        expect(fn () => $this->items->create($this->admin, itemData(['name' => 'Other']), variantData(['sku' => 'ts-01'])))
            ->toThrow(InvalidArgumentException::class, 'already uses this SKU')
            ->and(fn () => $this->items->addVariant($this->admin, $item, variantData()))
            ->toThrow(InvalidArgumentException::class, 'at least one option')
            ->and(fn () => $this->items->addVariant($this->admin, $item, variantData(['options' => ['Size' => '']])))
            ->toThrow(InvalidArgumentException::class, 'a name and a value')
            ->and(fn () => $this->items->addVariant($this->admin, $item, variantData(['options' => ['A' => '1', 'B' => '2', 'C' => '3', 'D' => '4']])))
            ->toThrow(InvalidArgumentException::class, 'up to 3 options');

        $large = $this->items->addVariant($this->admin, $item, variantData(['options' => ['Size' => 'L', 'Colour' => 'Blue']]), ['Size' => 'M', 'Colour' => 'Blue']);
        expect($large->fresh()?->options)->toEqualCanonicalizing(['Size' => 'L', 'Colour' => 'Blue']);
    });
});

it('pages items by id, newest first, with = lookups for SKUs', function () {
    $this->context->run($this->tenant, function () {
        $made = [];
        foreach (range(1, 5) as $n) {
            $made[] = $this->items->create($this->admin, itemData(['name' => "Item {$n}"]), variantData(['sku' => "SKU-{$n}"]))->id;
        }

        // UUIDv7 ids sort by time; as strings, the same order as uuid.
        $newestFirst = $made;
        rsort($newestFirst);

        $list = app(ItemList::class);
        $first = $list->page(null, null, null, false, null, 2);
        $second = $list->page(null, null, null, false, $first['next'], 2);
        $third = $list->page(null, null, null, false, $second['next'], 2);

        expect([...$first['items']->pluck('id'), ...$second['items']->pluck('id'), ...$third['items']->pluck('id')])
            ->toBe($newestFirst)
            ->and($third['next'])->toBeNull()
            ->and($list->page('sku-3', null, null, false, null)['items']->pluck('name')->all())->toBe(['Item 3'])
            ->and($list->page('item', null, null, false, null)['items'])->toHaveCount(5)
            ->and($list->page('100%', null, null, false, null)['items'])->toHaveCount(0)
            ->and($list->bySku('sku-2')?->item->name)->toBe('Item 2');
    });
});

it('pages with comparisons that keep their index under row-level security', function () {
    // Keyset pages compare uuids, counter sync timestamps: both leakproof,
    // so the planner may use the index under RLS (ADR 0014 V5, ADR 0028 §7).
    $rows = DB::select("SELECT proname, proleakproof FROM pg_catalog.pg_proc WHERE proname IN ('uuid_lt', 'uuid_gt', 'uuid_eq', 'timestamptz_gt', 'timestamptz_ge') ORDER BY proname");

    expect(collect($rows)->mapWithKeys(fn ($row) => [$row->proname => $row->proleakproof])->all())->toBe([
        'timestamptz_ge' => true,
        'timestamptz_gt' => true,
        'uuid_eq' => true,
        'uuid_gt' => true,
        'uuid_lt' => true,
    ]);
});

it('never lets the runtime user delete item master rows', function () {
    $this->context->run($this->tenant, function () {
        $this->items->create($this->admin, itemData(), variantData(), '96385074');

        foreach (['item_categories', 'brands', 'items', 'item_variants', 'item_packs', 'item_barcodes'] as $table) {
            expectSqlState('42501', fn () => DB::delete("DELETE FROM public.{$table}"));
        }

        expect(fn () => Item::query()->firstOrFail()->delete())->toThrow(LogicException::class, 'never deleted');
        expectSqlState('23514', fn () => DB::update("UPDATE public.item_variants SET options = '[]'::jsonb"));
        expectSqlState('23514', fn () => DB::update('UPDATE public.item_variants SET sale_price_paise = -1'));
    });
});

it('keeps one business\'s items from another', function () {
    $other = tenantWithRoles('Other shop');

    $this->context->run($this->tenant, fn () => $this->items->create($this->admin, itemData(), variantData(['sku' => 'MINE']), '96385074'));

    $this->context->run($other, function () {
        expect(Item::query()->count())->toBe(0)
            ->and(app(ItemList::class)->byBarcode('96385074'))->toBeNull()
            ->and(app(ItemList::class)->bySku('MINE'))->toBeNull();
    });
});

it('restores an archived item with the barcodes still free, for the whole business only, audited', function () {
    $this->context->run($this->tenant, function () {
        $item = $this->items->create($this->admin, itemData(), variantData(), '96385074');
        $variant = ItemVariant::query()->where('item_id', $item->id)->sole();
        $this->items->addBarcode($this->admin, $variant, '036000291452');
        $this->items->archive($this->admin, $item);

        // Meanwhile another item takes one of its barcodes.
        $other = $this->items->create($this->admin, itemData(['name' => 'Linen shirt']), variantData(), '96385074');

        expect(fn () => $this->items->restore(branchInventory(), $item->fresh() ?? $item))
            ->toThrow(AuthorizationException::class, 'for the whole business');

        $left = $this->items->restore($this->admin, $item->fresh() ?? $item);
        $list = app(ItemList::class);

        expect($left)->toBe(['Barcode 96385074 is now on “Linen shirt”.'])
            ->and($item->fresh()?->archived_at)->toBeNull()
            ->and($list->byBarcode('036000291452')?->variant->item_id)->toBe($item->id)
            ->and($list->byBarcode('96385074')?->variant->item_id)->toBe($other->id)
            ->and(DB::table('audit_log')->where('subject_id', $item->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['item.created', 'item.archived', 'item.restored'])
            ->and(DB::table('audit_log')->where('action', 'item_barcode.restored')->count())->toBe(1)
            ->and(fn () => $this->items->restore($this->admin, $item->fresh() ?? $item))
            ->toThrow(InvalidArgumentException::class, 'This item is in use.');
    });
});

it('restores a variant without a SKU taken since, and a pack unless the same one is in use again', function () {
    $this->context->run($this->tenant, function () {
        $box = fn (): Unit => Unit::query()->where('system_key', 'box')->sole();
        $item = $this->items->create($this->admin, itemData(), variantData());
        $red = $this->items->addVariant($this->admin, $item, variantData(['sku' => 'CS-RED', 'options' => ['Colour' => 'Red']]), ['Colour' => 'White']);
        $this->items->addBarcode($this->admin, $red, '96385074');
        $this->items->archiveVariant($this->admin, $red);
        $this->items->create($this->admin, itemData(['name' => 'Red scarf']), variantData(['sku' => 'cs-red']));

        $left = $this->items->restoreVariant($this->admin, $red->fresh() ?? $red);

        expect($left)->toBe(['SKU CS-RED is now on “Red scarf”, so the variant comes back without it.'])
            ->and($red->fresh()?->sku)->toBeNull()
            ->and($red->fresh()?->archived_at)->toBeNull()
            ->and(app(ItemList::class)->byBarcode('96385074')?->variant->id)->toBe($red->id)
            ->and(DB::table('audit_log')->where('subject_id', $red->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['item_variant.created', 'item_variant.archived', 'item_variant.restored']);

        $pack = $this->items->addPack($this->admin, $item, $box(), '10', 'both', null);
        $this->items->archivePack($this->admin, $pack);
        $again = $this->items->addPack($this->admin, $item, $box(), '10', 'sale', null);

        expect(fn () => $this->items->restorePack($this->admin, $pack->fresh() ?? $pack))
            ->toThrow(InvalidArgumentException::class, 'This item has the same pack in use again.');

        $this->items->archivePack($this->admin, $again);

        expect($this->items->restorePack($this->admin, $pack->fresh() ?? $pack))->toBe([])
            ->and($pack->fresh()?->archived_at)->toBeNull()
            ->and(DB::table('audit_log')->where('subject_id', $pack->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['item_pack.created', 'item_pack.archived', 'item_pack.restored']);
    });
});

it('asks for the main variant’s options with the first extra variant, and sets them in the same change', function () {
    $this->context->run($this->tenant, function () {
        $item = $this->items->create($this->admin, itemData(), variantData());
        $main = ItemVariant::query()->where('item_id', $item->id)->sole();

        try {
            $this->items->addVariant($this->admin, $item, variantData(['options' => ['Size' => 'L']]));
            $this->fail('The main variant needed options.');
        } catch (FieldErrors $e) {
            expect($e->errors)->toBe(['main_options' => 'Give the main variant its options too, such as Size: M.']);
        }

        expect(fn () => $this->items->addVariant($this->admin, $item, variantData(['options' => ['Size' => 'L']]), ['Size' => 'L']))
            ->toThrow(FieldErrors::class, 'The main variant and the new one need different options.')
            ->and($this->items->mainNeedingOptions($item)?->id)->toBe($main->id);

        $this->items->addVariant($this->admin, $item, variantData(['options' => ['Size' => 'L']]), ['Size' => 'M']);

        expect($main->fresh()?->options)->toBe(['Size' => 'M'])
            ->and(DB::table('audit_log')->where('subject_id', $main->id)->orderBy('seq')->pluck('action')->all())
            ->toBe(['item_variant.created', 'item_variant.changed'])
            ->and($this->items->mainNeedingOptions($item))->toBeNull();

        // A third variant asks nothing more of the main one.
        $this->items->addVariant($this->admin, $item, variantData(['options' => ['Size' => 'S']]));
        expect(ItemVariant::query()->where('item_id', $item->id)->count())->toBe(3);
    });
});

it('packs a counted item in counts, and a measured one in counts or its own kind of measure', function () {
    $this->context->run($this->tenant, function () {
        $unit = fn (string $key): Unit => Unit::query()->where('system_key', $key)->sole();
        $rice = $this->items->create($this->admin, itemData(['name' => 'Rice', 'base_unit_id' => $unit('kg')->id]), variantData(['mrp_paise' => null]));
        $shirt = $this->items->create($this->admin, itemData(), variantData());

        // A counted item: count packs only.
        expect(fn () => $this->items->addPack($this->admin, $shirt, $unit('kg'), '1', 'both', null))
            ->toThrow(FieldErrors::class, 'so its packs are counted too');

        // A measured item: bought in a 25 kg bag, sold loose by the kg.
        $this->items->addPack($this->admin, $rice, $unit('bag'), '25', 'purchase', null);
        $this->items->addPack($this->admin, $rice, $unit('g'), '0.001', 'sale', null);
        $this->items->addPack($this->admin, $shirt, $unit('box'), '10', 'both', null);
        expect(ItemPack::query()->count())->toBe(3);
    });
});

it('never packs a measured item in another kind of measure', function () {
    $this->context->run($this->tenant, function () {
        $unit = fn (string $key): Unit => Unit::query()->where('system_key', $key)->sole();
        $rice = $this->items->create($this->admin, itemData(['name' => 'Rice', 'base_unit_id' => $unit('kg')->id]), variantData(['mrp_paise' => null]));
        $oil = $this->items->create($this->admin, itemData(['name' => 'Mustard oil', 'base_unit_id' => $unit('l')->id]), variantData(['mrp_paise' => null]));

        try {
            $this->items->addPack($this->admin, $rice, $unit('l'), '1', 'both', null);
            $this->fail('A litre pack of an item sold by the kg was accepted.');
        } catch (FieldErrors $e) {
            expect(array_keys($e->errors))->toBe(['unit_id'])
                ->and($e->getMessage())->toContain('This item is sold in kilograms, so a pack is either counted')
                ->and($e->getMessage())->toContain('Litre measures something else.');
        }

        expect(fn () => $this->items->addPack($this->admin, $oil, $unit('m'), '1', 'both', null))
            ->toThrow(FieldErrors::class, 'Metre measures something else.')
            ->and(fn () => $this->items->addPack($this->admin, $oil, $unit('g'), '1000', 'both', null))
            ->toThrow(FieldErrors::class, 'Gram measures something else.')
            ->and(ItemPack::query()->count())->toBe(0);

        // A 15 l tin is a count pack, so it's fine.
        $this->items->addPack($this->admin, $oil, $unit('pack'), '15', 'purchase', null);
        expect(ItemPack::query()->count())->toBe(1);
    });
});

it('says the HSN library isn’t loaded yet, rather than that a code isn’t in it', function () {
    $this->context->run($this->tenant, function () {
        expect(app(HsnCodes::class)->isLoaded())->toBeFalse()
            ->and(fn () => $this->items->create($this->admin, itemData(['hsn_code' => '61091000']), variantData()))
            ->toThrow(FieldErrors::class, 'The HSN library hasn’t been loaded yet, so leave this blank for now.');
    });
});

it('reports every refused field of a new item at once', function () {
    $this->context->run($this->tenant, function () {
        try {
            $this->items->create($this->admin, itemData(['name' => '  ']), variantData(['sale_price_paise' => -1, 'sku' => 'has space']), '8901030865271');
            $this->fail('The item was accepted.');
        } catch (FieldErrors $e) {
            expect(array_keys($e->errors))->toEqualCanonicalizing(['name', 'sale_price', 'sku', 'barcode']);
        }
    });
});
