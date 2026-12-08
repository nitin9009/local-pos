<?php

declare(strict_types=1);

use App\Items\ItemService;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Tax\HsnImport;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Items and the HSN/SAC library (ADR 0028 §4): a nullable foreign key, 4,
 * 6 or 8 digits, refused if retired when set, flagged if retired later;
 * goods take HSN and services SAC. A suggested rate is shown with its
 * source and date, and only "Use this rate" applies it.
 *
 * The library is written only by the owner, and the foreign key needs the
 * rows committed, so the owner commits a few codes for each test. Each test
 * ends by rolling back its own transaction (which held the items pointing
 * at them), then the owner removes the codes.
 */

const ITEM_HSN_CODES = ['6109', '61091000', '610990', '998314'];

beforeEach(function () {
    $this->owner = DB::connection(HsnImport::CONNECTION);
    $rows = [
        ['code' => '6109', 'kind' => 'hsn', 'description' => 'T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED', 'chapter' => '61', 'heading' => '6109', 'subheading' => null],
        ['code' => '61091000', 'kind' => 'hsn', 'description' => 'OF COTTON', 'chapter' => '61', 'heading' => '6109', 'subheading' => '610910', 'suggested_rate' => '5', 'rate_source' => 'Notification 9/2025-Central Tax (Rate)', 'rate_effective_from' => '2025-09-22'],
        ['code' => '610990', 'kind' => 'hsn', 'description' => 'OF OTHER TEXTILE MATERIALS', 'chapter' => '61', 'heading' => '6109', 'subheading' => '610990', 'retired_at' => now()],
        ['code' => '998314', 'kind' => 'sac', 'description' => 'Information technology consulting services', 'chapter' => '99', 'heading' => '9983', 'subheading' => '998314'],
    ];
    foreach ($rows as $row) {
        $this->owner->table('hsn_codes')->insertOrIgnore($row);
    }

    $this->tenant = tenantWithRoles('HSN shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
    $this->items = app(ItemService::class);
});

afterEach(function () {
    $runtime = DB::connection();

    while ($runtime->transactionLevel() > 0) {
        $runtime->rollBack();
    }

    $this->owner->table('hsn_codes')->whereIn('code', ITEM_HSN_CODES)->delete();
});

/**
 * @return array{name: string, kind: string, category_id: null, brand_id: null, hsn_code: string|null, tax_rate_id: string, base_unit_id: string, prices_include_tax: bool}
 */
function hsnItem(?string $code, string $kind = 'goods'): array
{
    return [
        'name' => 'Item '.($code ?? 'without code'),
        'kind' => $kind,
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => $code,
        'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
        'prices_include_tax' => true,
    ];
}

/** @return array{sku: null, options: array{}, mrp_paise: null, sale_price_paise: int} */
function hsnVariant(): array
{
    return ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 49_900];
}

it('takes a 4-, 6- or 8-digit code in use, of the right kind', function () {
    $this->context->run($this->tenant, function () {
        expect($this->items->create($this->admin, hsnItem('61091000'), hsnVariant())->hsn_code)->toBe('61091000')
            ->and($this->items->create($this->admin, hsnItem('6109'), hsnVariant())->hsn_code)->toBe('6109')
            ->and($this->items->create($this->admin, hsnItem('998314', 'service'), hsnVariant())->hsn_code)->toBe('998314')
            ->and($this->items->create($this->admin, hsnItem(null), hsnVariant())->hsn_code)->toBeNull();

        expect(fn () => $this->items->create($this->admin, hsnItem('61'), hsnVariant()))
            ->toThrow(InvalidArgumentException::class, '4, 6 or 8 digits')
            ->and(fn () => $this->items->create($this->admin, hsnItem('610990'), hsnVariant()))
            ->toThrow(InvalidArgumentException::class, 'has been retired')
            ->and(fn () => $this->items->create($this->admin, hsnItem('12345678'), hsnVariant()))
            ->toThrow(InvalidArgumentException::class, 'isn’t in the code library')
            ->and(fn () => $this->items->create($this->admin, hsnItem('998314'), hsnVariant()))
            ->toThrow(InvalidArgumentException::class, 'services take a SAC code')
            ->and(fn () => $this->items->create($this->admin, hsnItem('61091000', 'service'), hsnVariant()))
            ->toThrow(InvalidArgumentException::class, 'services take a SAC code');

        // The database holds the shape and the reference too.
        expectSqlState('23514', fn () => DB::update("UPDATE public.items SET hsn_code = '61'"));
        expectSqlState('23503', fn () => DB::update("UPDATE public.items SET hsn_code = '99999999' WHERE kind = 'goods'"));
    });
});

it('keeps a code retired since it was set, and flags it in the list', function () {
    $item = $this->context->run($this->tenant, fn () => $this->items->create($this->admin, hsnItem('61091000'), hsnVariant()));

    $this->owner->table('hsn_codes')->where('code', '61091000')->update(['retired_at' => now()]);

    $this->context->run($this->tenant, function () use ($item) {
        // Saving other changes keeps the code; setting a retired one is refused.
        $this->items->update($this->admin, $item, [...array_diff_key(hsnItem('61091000'), ['kind' => 1, 'base_unit_id' => 1]), 'name' => 'Cotton T-shirt']);
        expect($item->fresh()?->hsn_code)->toBe('61091000')
            ->and(fn () => $this->items->update($this->admin, $item->fresh() ?? $item, [...array_diff_key(hsnItem('610990'), ['kind' => 1, 'base_unit_id' => 1]), 'name' => 'Cotton T-shirt']))
            ->toThrow(InvalidArgumentException::class, 'has been retired');
    });

    $this->actingAs($this->admin)->get(route('items.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('items.0.hsn_code', '61091000')
            ->where('items.0.hsn_retired', true));
});

it('shows a suggested rate with its source and date, and applies it only when asked', function () {
    $page = $this->actingAs($this->admin)->get(route('items.create'))->assertOk();
    $version = $page->viewData('page')['version'];
    $gst5 = $this->context->run($this->tenant, fn () => TaxRate::query()->where('system_key', 'gst_5')->sole());

    // Not sent until the form asks for it.
    $page->assertInertia(fn (Assert $p) => $p->missing('hsnLookup'));

    $lookup = $this->actingAs($this->admin)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'masters/item',
            'X-Inertia-Partial-Data' => 'hsnLookup',
        ])
        ->get(route('items.create', ['hsn' => '61091000']))
        ->assertOk()
        ->json('props.hsnLookup');

    expect($lookup['code'])->toBe(['code' => '61091000', 'kind' => 'hsn', 'description' => 'OF COTTON', 'retired' => false])
        ->and($lookup['suggestion'])->toBe([
            'code' => '61091000',
            'rate' => '5',
            'source' => 'Notification 9/2025-Central Tax (Rate)',
            'effective_from' => '2025-09-22',
            // GST 5%, not the apparel rate with its price slab.
            'tax_rate' => ['id' => $gst5->id, 'name' => 'GST 5%'],
        ]);

    $heading = $this->actingAs($this->admin)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'masters/item',
            'X-Inertia-Partial-Data' => 'hsnLookup',
        ])
        ->get(route('items.create', ['hsn' => '6109']))
        ->json('props.hsnLookup');

    // Codes in use under the heading; the retired one is left out.
    expect(array_column($heading['under'], 'code'))->toBe(['6109', '61091000'])
        ->and($heading['suggestion'])->toBeNull();

    // The server never fills in a rate: without one, the item isn't saved.
    $this->actingAs($this->admin)->post(route('items.store'), [
        'name' => 'Cotton T-shirt',
        'kind' => 'goods',
        'base_unit_id' => $this->context->run($this->tenant, fn () => Unit::query()->where('system_key', 'pcs')->sole()->id),
        'hsn_code' => '61091000',
        'prices_include_tax' => '1',
        'sale_price' => '499',
    ])->assertSessionHasErrors('tax_rate_id');

    $this->context->run($this->tenant, fn () => expect(Item::query()->count())->toBe(0));
});
