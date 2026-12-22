<?php

declare(strict_types=1);

use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\TenantContext;

/*
 * The item form's warning for a price in the band above a slab (ADR 0030
 * amendment of 22 Dec 2026). Apparel: 5% up to ₹2,500 a piece, 18% above;
 * a price that includes tax above ₹2,625 and up to ₹2,950 fits neither,
 * and billing charges 18%. The price is saved; the page is told.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Band shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin', owner: true));
    [$this->pcs, $this->apparel, $this->gst5] = $this->context->run($this->tenant, fn () => [
        Unit::query()->where('system_key', 'pcs')->sole()->id,
        TaxRate::query()->where('system_key', 'apparel')->sole()->id,
        TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
    ]);
});

/**
 * @param  array<string, mixed>  $form
 * @return array<string, mixed>
 */
function bwItemForm(array $form = []): array
{
    return [
        'name' => 'Kurta',
        'kind' => 'goods',
        'base_unit_id' => test()->pcs,
        'tax_rate_id' => test()->apparel,
        'prices_include_tax' => '1',
        'sale_price' => '2800',
        ...$form,
    ];
}

/** @return list<array<string, mixed>>|null */
function bwFlash(): ?array
{
    /** @var list<array<string, mixed>>|null */
    return data_get(session('inertia.flash_data'), 'inBand');
}

function bwItem(string $name): Item
{
    return test()->context->run(test()->tenant, fn () => Item::query()->where('name', $name)->sole());
}

it('saves a new item priced in the band, and names the prices either side', function () {
    $this->actingAs($this->admin)->post(route('items.store'), bwItemForm())->assertSessionHasNoErrors();

    $flash = bwFlash();
    expect($flash)->toHaveCount(1)
        ->and((array) ($flash[0]['options'] ?? null))->toBe([])
        ->and($flash[0] ?? [])->toMatchArray([
            'is_default' => true,
            'pack' => null,
            'price_paise' => 280_000,
            'rate' => '18',
            'lower_rate' => '5',
            'lower_up_to_paise' => 262_500,
            'clear_from_paise' => 295_001,
        ]);
    $this->context->run($this->tenant, fn () => expect(ItemVariant::query()->where('item_id', bwItem('Kurta')->id)->sole()->sale_price_paise)->toBe(280_000));
});

it('says nothing outside the band, before tax, or for a rate without a slab', function (array $form, bool $noSlab) {
    $this->actingAs($this->admin)->post(route('items.store'), bwItemForm([...$form, ...($noSlab ? ['tax_rate_id' => $this->gst5] : [])]))->assertSessionHasNoErrors();

    expect(bwFlash())->toBeNull();
})->with([
    'the lower rate fits' => [['sale_price' => '2625'], false],
    'clear of the band' => [['sale_price' => '2950.01'], false],
    'prices before tax' => [['prices_include_tax' => '0'], false],
    'no slab' => [[], true],
]);

it('warns for a variant added or repriced in the band, that variant only', function () {
    $this->actingAs($this->admin)->post(route('items.store'), bwItemForm(['sale_price' => '2000']))->assertSessionHasNoErrors();
    $item = bwItem('Kurta');

    $this->actingAs($this->admin)->post(route('items.variants.store', $item->id), [
        'options' => [['name' => 'Size', 'value' => 'XL']],
        'main_options' => [['name' => 'Size', 'value' => 'M']],
        'sale_price' => '2950',
    ])->assertSessionHasNoErrors();

    $flash = bwFlash();
    expect($flash)->toHaveCount(1)
        ->and($flash[0]['is_default'] ?? null)->toBeFalse()
        ->and((array) ($flash[0]['options'] ?? []))->toBe(['Size' => 'XL'])
        ->and($flash[0]['price_paise'] ?? null)->toBe(295_000);

    $variant = $this->context->run($this->tenant, fn () => ItemVariant::query()->where('item_id', $item->id)->where('is_default', false)->sole());

    // Out of the band: no warning.
    session()->forget('inertia.flash_data');
    $this->actingAs($this->admin)->put(route('items.variants.update', $variant->id), ['options' => [['name' => 'Size', 'value' => 'XL']], 'sale_price' => '3100'])->assertSessionHasNoErrors();
    expect(bwFlash())->toBeNull();

    // Back into it: warned.
    $this->actingAs($this->admin)->put(route('items.variants.update', $variant->id), ['options' => [['name' => 'Size', 'value' => 'XL']], 'sale_price' => '2700'])->assertSessionHasNoErrors();
    expect(bwFlash())->toHaveCount(1);

    // The same price again, with only the MRP changed: no new warning.
    session()->forget('inertia.flash_data');
    $this->actingAs($this->admin)->put(route('items.variants.update', $variant->id), ['options' => [['name' => 'Size', 'value' => 'XL']], 'sale_price' => '2700', 'mrp' => '2999'])->assertSessionHasNoErrors();
    expect(bwFlash())->toBeNull();
});

it('warns for every variant in the band when the item takes a rate with a slab', function () {
    $this->actingAs($this->admin)->post(route('items.store'), bwItemForm(['tax_rate_id' => $this->gst5]))->assertSessionHasNoErrors();
    $item = bwItem('Kurta');
    $this->actingAs($this->admin)->post(route('items.variants.store', $item->id), [
        'options' => [['name' => 'Size', 'value' => 'XL']],
        'main_options' => [['name' => 'Size', 'value' => 'M']],
        'sale_price' => '3500',
    ])->assertSessionHasNoErrors();
    $details = ['name' => 'Kurta', 'hsn_code' => null, 'prices_include_tax' => '1'];

    session()->forget('inertia.flash_data');
    $this->actingAs($this->admin)->put(route('items.update', $item->id), [...$details, 'name' => 'Cotton kurta', 'tax_rate_id' => $this->gst5])->assertSessionHasNoErrors();
    expect(bwFlash())->toBeNull();

    // Only the ₹2,800 one is in the band; ₹3,500 is clear of it.
    $this->actingAs($this->admin)->put(route('items.update', $item->id), [...$details, 'tax_rate_id' => $this->apparel])->assertSessionHasNoErrors();
    $flash = bwFlash();
    expect($flash)->toHaveCount(1)
        ->and($flash[0]['is_default'] ?? null)->toBeTrue()
        ->and($flash[0]['price_paise'] ?? null)->toBe(280_000);
});
