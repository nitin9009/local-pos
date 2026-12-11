<?php

declare(strict_types=1);

use App\Items\ItemService;
use App\Models\Item;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\TenantContext;
use Tests\Support\TranslationKeys;
use Tests\Support\ValidationMessages;

/*
 * No one is shown a raw field name ("The unit id field is required."). The
 * fields and rules come from the source (Tests\Support\ValidationMessages),
 * so a new field without a name in lang/en and lang/hi fails here, by name.
 */

it('finds the fields the application validates', function () {
    $fields = ValidationMessages::fields();

    // Inline rules, a wildcard, a form request and a validation trait.
    expect($fields)->toHaveKeys(['unit_id', 'factor', 'options.*.name', 'limits.max_return_paise', 'current_password', 'pin_code', 'state_code'])
        ->and(array_keys($fields['unit_id']))->toContain('required', 'uuid')
        ->and(count($fields))->toBeGreaterThan(80);
});

it('names every field and translates every rule, in English and Hindi', function (string $locale) {
    expect(ValidationMessages::problems($locale))->toBe([]);
})->with(['en', 'hi']);

it('notices a raw field name', function (string $message) {
    expect(ValidationMessages::faults($message, 'unit_id', 'en'))->not->toBe([]);
})->with([
    'The unit id field is required.',
    'The unit_id field is required.',
    'Choose the unit id.',
    'validation.required',
]);

it('puts no raw field name in the messages the application words itself', function () {
    $raw = array_values(array_filter(
        TranslationKeys::all(),
        fn (string $key): bool => preg_match('/[a-z0-9]_[a-z0-9]| id[ .,]/', (string) preg_replace('/:[a-z_]+/', '', $key)) === 1,
    ));

    expect($raw)->toBe([]);
});

it('asks for a pack in the item’s own unit, in the reader’s language', function () {
    $tenant = tenantWithRoles('Grocer');
    $english = User::factory()->withTwoFactor()->create();
    $hindi = User::factory()->withTwoFactor()->create(['locale' => 'hi']);
    $item = app(TenantContext::class)->run($tenant, function () use ($english, $hindi): Item {
        giveRole($english, 'admin', owner: true);
        giveRole($hindi, 'admin');

        return app(ItemService::class)->create($english, [
            'name' => 'Rice',
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', 'kg')->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 6_000]);
    });

    $this->actingAs($english)->post(route('items.packs.store', $item->id), ['purpose' => 'both'])->assertRedirect();
    expect(sessionError('unit_id'))->toBe('Choose a pack unit.')
        ->and(sessionError('factor'))->toBe('Enter how many kg are in one pack.');

    $this->actingAs($hindi)->post(route('items.packs.store', $item->id), ['purpose' => 'both'])->assertRedirect();
    expect(sessionError('unit_id'))->toBe('पैक की यूनिट चुनें।')
        ->and(sessionError('factor'))->toBe('लिखें कि एक पैक में कितने kg आते हैं।');
});
