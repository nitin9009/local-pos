<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Imports\Imports;
use App\Items\ItemService;
use App\Jobs\RunImport;
use App\Models\Company;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemPack;
use App\Models\ItemVariant;
use App\Models\Role;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Packs from a CSV file (ADR 0033, amendment of 22 Dec 2026): checked
 * first with nothing saved, each problem by line and column; lines for the
 * same item, unit and factor one pack, each adding its variant's barcode;
 * added through ItemService with the import's ID in the audit; a pack
 * already there skipped, saying what differs, never changed; the item
 * form's rights; and a fixed number of queries.
 *
 * Toor dal is counted in kg (SKU DAL-1); the cotton shirt in pieces, sizes
 * M and L (SH-M, SH-L); neem soap carries the barcode 8901234567890;
 * alteration is a service (ALT-1).
 */

beforeEach(function () {
    Queue::fake();

    $this->tenant = tenantWithRoles('Pack import shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->imports = app(Imports::class);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->admin, 'admin', owner: true);
        $shirt = pkItem($this->admin, 'Cotton shirt', 'pcs', 'SH-M');
        $large = app(ItemService::class)->addVariant($this->admin, $shirt, ['sku' => 'SH-L', 'options' => ['Size' => 'L'], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000], ['Size' => 'M']);

        return [
            'company' => Company::factory()->create(['state_code' => '27']),
            'dal' => pkItem($this->admin, 'Toor dal', 'kg', 'DAL-1'),
            'shirt' => $shirt,
            'large' => $large,
            'soap' => pkItem($this->admin, 'Neem soap', 'pcs', 'SOAP-1', 'goods', '8901234567890'),
            'service' => pkItem($this->admin, 'Alteration', 'nos', 'ALT-1', 'service'),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }
});

const PK_PACKS = 'sku,pack_unit,factor,pack_barcode,pack_price';

/** @param  list<string>  $lines */
function pkCsv(array $lines): string
{
    return PK_PACKS."\r\n".implode("\r\n", $lines)."\r\n";
}

/** Saves every chunk of a confirmed import, as the queued job does. */
function pkRun(Import $import): Import
{
    while (app(Imports::class)->runChunk($import->id)) {
        // Next chunk.
    }

    return $import->refresh();
}

/** An EAN-13 barcode from its first 12 digits. */
function pkEan(string $first12): string
{
    $sum = 0;

    foreach (str_split($first12) as $i => $digit) {
        $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
    }

    return $first12.((10 - $sum % 10) % 10);
}

function pkItem(User $owner, string $name, string $unit, string $sku, string $kind = 'goods', ?string $barcode = null): Item
{
    return app(ItemService::class)->create($owner, [
        'name' => $name,
        'kind' => $kind,
        'category_id' => null,
        'brand_id' => null,
        'hsn_code' => null,
        'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
        'base_unit_id' => Unit::query()->where('system_key', $unit)->sole()->id,
        'prices_include_tax' => true,
    ], ['sku' => $sku, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000], $barcode);
}

function pkUnit(string $key): Unit
{
    return Unit::query()->where('system_key', $key)->sole();
}

function pkVariant(string $sku): ItemVariant
{
    return ItemVariant::query()->where('sku', $sku)->sole();
}

/** @return list<array{0: int|null, 1: string|null}> each problem's line and column */
function pkProblems(Import $import): array
{
    return array_map(fn (array $error): array => [$error['line'], $error['column']], $import->errors ?? []);
}

/** @return list<array<string, mixed>> */
function pkAudit(string $action): array
{
    return DB::table('audit_log')->where('action', $action)->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'context' => json_decode((string) $row->context, true),
            'new' => json_decode((string) $row->new_values, true),
        ])->all();
}

it('checks packs by SKU, makes one pack of the lines for the same item, unit and factor, saves nothing until confirmed, then adds each through ItemService with its barcodes', function () {
    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->admin, 'packs', 'packs.csv', pkCsv([
            'dal-1,bag,30,'.pkEan('890123456781').',"3,450"',
            'SH-M,box,10,'.pkEan('890123456782').',650',
            // The same pack, spelt otherwise, for the other size.
            'SH-L,Box,10.000,'.pkEan('890123456783').',',
        ]));

        expect($import->status)->toBe(Import::STATUS_READY)
            ->and($import->record_count)->toBe(2)
            ->and($import->summary)->toEqual(['create' => 2, 'skip' => 0, 'differ' => 0, 'new' => [], 'notes' => []])
            ->and(ItemPack::query()->count())->toBe(0);

        $rows = ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get();

        expect($rows->map(fn (ImportRow $row): array => [$row->first_line, $row->last_line, $row->data['pack'] ?? null, $row->data['price_paise'] ?? null])->all())->toBe([
            [2, 2, 'bag (30 kg)', 345_000],
            [3, 4, 'box (10 pcs)', 65_000],
        ]);

        $this->imports->confirm($this->admin, $import);
        Queue::assertPushed(RunImport::class);
        $import = pkRun($import);
        $bag = ItemPack::query()->where('item_id', $this->dal->id)->sole();
        $box = ItemPack::query()->where('item_id', $this->shirt->id)->sole();

        expect($import->status)->toBe(Import::STATUS_DONE)
            ->and([$import->created_count, $import->skipped_count, $import->failed_count])->toBe([2, 0, 0])
            ->and([$bag->unit_id, $bag->factor, $bag->purpose, $bag->price_paise])->toBe([pkUnit('bag')->id, '30.000', 'both', 345_000])
            ->and([$box->unit_id, $box->factor, $box->price_paise])->toBe([pkUnit('box')->id, '10.000', 65_000])
            ->and(ItemBarcode::query()->whereNotNull('pack_id')->orderBy('barcode')->get()->map(fn (ItemBarcode $code): array => [$code->barcode, $code->variant_id, $code->pack_id])->all())->toBe([
                [pkEan('890123456781'), pkVariant('DAL-1')->id, $bag->id],
                [pkEan('890123456782'), pkVariant('SH-M')->id, $box->id],
                [pkEan('890123456783'), pkVariant('SH-L')->id, $box->id],
            ])
            ->and(ImportRow::query()->where('import_id', $import->id)->orderBy('position')->pluck('record_id')->all())->toBe([$bag->id, $box->id])
            ->and(collect(pkAudit('item_pack.created'))->pluck('context.import_id')->all())->toBe([$import->id, $import->id])
            ->and(collect(pkAudit('item_barcode.created'))->filter(fn (array $entry): bool => ($entry['new']['pack_id'] ?? null) !== null)->pluck('context.import_id')->unique()->all())->toBe([$import->id])
            ->and(pkAudit('import.completed')[0]['new'] ?? null)->toEqual(['kind' => 'packs', 'created' => 2, 'skipped' => 0, 'failed' => 0]);
    });
});

it('lists each pack problem by line and column, as the item form refuses them, and keeps no lines', function () {
    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->admin, 'packs', 'bad.csv', pkCsv([
            'NOPE,bag,30,,',
            'ALT-1,bag,1,,',
            'DAL-1,crate,30,,',
            'DAL-1,kg,30,,',
            'SH-M,kg,10,,',
            'DAL-1,bag,0,,',
            'DAL-1,bag,30.0005,,',
            'SH-M,box,2.5,,',
            'DAL-1,g,500,,',
            'DAL-1,bag,30,8901234567890,',
            'DAL-1,pack,5,8901234567891,',
            'DAL-1,pack,5,,abc',
            ',bag,30,,',
        ]));

        expect($import->status)->toBe(Import::STATUS_INVALID)
            ->and(pkProblems($import))->toBe([
                [2, 'sku'],
                [3, 'sku'],
                [4, 'pack_unit'],
                [5, 'pack_unit'],
                [6, 'pack_unit'],
                [7, 'factor'],
                [8, 'factor'],
                [9, 'factor'],
                [10, 'factor'],
                [11, 'pack_barcode'],
                [12, 'pack_barcode'],
                [13, 'pack_price'],
                [14, 'sku'],
            ])
            ->and(collect($import->errors)->pluck('message')->all())->toContain(
                'No item has the SKU “NOPE”.',
                'Packs are for goods, not services.',
                'There is no unit “crate”. Use a unit’s symbol or name from Masters → Units, such as kg.',
                'A pack is in a different unit from the item’s own unit.',
                'This item is counted in pieces, so its packs are counted too, such as a box or a dozen.',
                'Enter how many kg are in one pack, with up to 3 decimal places.',
                'A quantity in pieces can have up to 0 decimal places, so a pack can’t hold 2.5.',
                '1 g is 0.001 kg by the fixed conversion, so enter 0.001.',
                'This barcode is already on “Neem soap”. Archive it there first.',
                'Enter an amount in rupees and paise, such as 49.50.',
                'Enter the SKU of the item, or of the variant whose barcode this is.',
            )
            ->and(ImportRow::query()->where('import_id', $import->id)->count())->toBe(0);

        // An archived variant is a problem too.
        app(ItemService::class)->archiveVariant($this->admin, $this->large);
        $archived = $this->imports->upload($this->admin, 'packs', 'archived.csv', pkCsv(['SH-L,box,10,,']));

        expect(pkProblems($archived))->toBe([[2, 'sku']])
            ->and($archived->errors[0]['message'] ?? null)->toBe('“Cotton shirt” is archived. Restore it, or leave this line out.');
    });
});

it('skips a pack already there, saying whether its barcodes or price differ, and refuses a barcode, a SKU’s pack or two prices on two lines', function () {
    $this->context->run($this->tenant, function () {
        $items = app(ItemService::class);
        $box = $items->addPack($this->admin, $this->shirt, pkUnit('box'), '10', 'sale', 60_000);
        $items->addBarcode($this->admin, pkVariant('SH-M'), pkEan('890123456784'), $box);

        $import = $this->imports->upload($this->admin, 'packs', 'again.csv', pkCsv([
            // Its own barcode, at its own price: nothing differs.
            'SH-M,box,10,'.pkEan('890123456784').',600',
            // A barcode it hasn't got: different in the file, not saved.
            'SH-L,box,10,'.pkEan('890123456785').',',
            'DAL-1,bag,30,,',
        ]));
        $rows = ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get();

        expect($import->status)->toBe(Import::STATUS_READY)
            ->and($import->summary)->toEqual(['create' => 1, 'skip' => 1, 'differ' => 1, 'new' => [], 'notes' => []])
            ->and($rows->map(fn (ImportRow $row): array => [$row->status, $row->existing_id, $row->differs])->all())->toBe([
                ['skip', $box->id, ['pack_barcode']],
                ['pending', null, null],
            ]);

        $this->imports->confirm($this->admin, $import);
        $import = pkRun($import);

        expect([$import->created_count, $import->skipped_count])->toBe([1, 1])
            ->and($box->refresh()->price_paise)->toBe(60_000)
            ->and($box->purpose)->toBe('sale')
            ->and(ItemBarcode::query()->where('barcode', pkEan('890123456785'))->exists())->toBeFalse();

        $bad = $this->imports->upload($this->admin, 'packs', 'twice.csv', pkCsv([
            'DAL-1,pack,5,'.pkEan('890123456786').',100',
            'DAL-1,set,2,'.pkEan('890123456786').',',
            'DAL-1,pack,5.000,,',
            'SH-M,set,3,,100',
            'SH-L,set,3,,120',
            // Another variant's barcode for the shirt's box.
            'SH-L,box,10,'.pkEan('890123456784').',',
        ]));

        expect(pkProblems($bad))->toBe([
            [3, 'pack_barcode'],
            [4, 'sku'],
            [6, 'pack_price'],
            [7, 'pack_barcode'],
        ])
            ->and(collect($bad->errors)->pluck('message')->all())->toBe([
                'This barcode is also on line 2.',
                'Line 2 adds the same pack for this SKU.',
                'Line 5 is the same pack with another price. A pack has one price.',
                'This barcode is already on “Cotton shirt”. Archive it there first.',
            ]);
    });
});

it('adds packs with prices with items.manage anywhere, as the item form does, and refuses those without it', function () {
    $clerk = User::factory()->create();
    $accountant = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, function () use ($clerk, $accountant) {
        $role = app(RoleService::class)->create($this->admin, 'Item clerk', 3, Role::SCOPE_COMPANY, ['items.manage'], roleLimits());
        giveRole($clerk, $role, $this->company);
        giveRole($accountant, 'accountant');

        $import = $this->imports->upload($clerk, 'packs', 'packs.csv', pkCsv(['DAL-1,bag,30,,"1,500"']));
        $this->imports->confirm($clerk, $import);

        expect(pkRun($import)->created_count)->toBe(1)
            ->and(ItemPack::query()->where('item_id', $this->dal->id)->value('price_paise'))->toBe(150_000)
            ->and(fn () => $this->imports->upload($accountant, 'packs', 'packs.csv', pkCsv(['DAL-1,bag,25,,'])))
            ->toThrow(AuthorizationException::class);
    });
});

it('skips a pack added since the check, and fails only the pack whose barcode was taken since, adding the rest', function () {
    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->admin, 'packs', 'late.csv', pkCsv([
            'DAL-1,bag,30,,',
            'SH-M,box,10,'.pkEan('890123456787').',',
            'DAL-1,pack,5,,',
        ]));

        $items = app(ItemService::class);
        $bag = $items->addPack($this->admin, $this->dal, pkUnit('bag'), '30', 'both', null);
        $items->addBarcode($this->admin, pkVariant('SOAP-1'), pkEan('890123456787'));

        $this->imports->confirm($this->admin, $import);
        $import = pkRun($import);
        $rows = ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get();

        expect($import->status)->toBe(Import::STATUS_DONE)
            ->and([$import->created_count, $import->skipped_count, $import->failed_count])->toBe([1, 1, 1])
            ->and($rows->map(fn (ImportRow $row): array => [$row->status, $row->existing_id])->all())->toBe([
                ['skipped', $bag->id],
                ['failed', null],
                ['created', null],
            ])
            ->and($rows[1]->message)->toBe('This barcode is already on “Neem soap”. Archive it there first.')
            // Nothing of the failed pack stays.
            ->and(ItemPack::query()->where('item_id', $this->shirt->id)->exists())->toBeFalse();
    });
});

it('checks a packs file in a fixed number of queries, however long it is', function () {
    $count = function (Closure $check): int {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries++;
        });
        $check();
        DB::flushQueryLog();

        return $queries;
    };

    $this->context->run($this->tenant, function () use ($count) {
        $file = fn (int $n): Closure => fn () => $this->imports->upload($this->admin, 'packs', 'n.csv', pkCsv([
            ...array_map(fn (int $i): string => "DAL-1,bag,{$i},".pkEan('8901300'.str_pad((string) $i, 5, '0', STR_PAD_LEFT)).',', range(1, $n)),
            ...array_map(fn (int $i): string => "SH-M,set,{$i},,{$i}", range(1, $n)),
            ...array_map(fn (int $i): string => "SH-L,set,{$i},,", range(1, $n)),
        ]));

        expect($count($file(40)))->toBe($count($file(1)));
    });
});

it('uploads, shows and confirms packs through the pages, behind items.manage, with the units to copy', function () {
    $accountant = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($accountant, 'accountant'));

    $this->actingAs($this->admin)->get(route('imports.packs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('imports/index')
            ->where('kind', 'packs')
            ->where('columns.0', ['key' => 'sku', 'required' => true])
            ->where('columns.3', ['key' => 'pack_barcode', 'required' => false])
            ->where('unitNames', fn ($units): bool => collect($units)->contains(fn (array $unit): bool => $unit['symbol'] === 'bag')));

    expect(route('imports.packs.index', absolute: false))->toBe('/imports/packs');

    $response = $this->actingAs($this->admin)->post(route('imports.packs.store'), [
        'file' => UploadedFile::fake()->createWithContent('packs.csv', pkCsv(['DAL-1,bag,30,'.pkEan('890123456781').',1500'])),
    ]);
    $import = $this->context->run($this->tenant, fn (): Import => Import::query()->where('kind', 'packs')->sole());
    $response->assertRedirect(route('imports.packs.show', $import->id));

    $this->actingAs($this->admin)->get(route('imports.packs.show', $import->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('imports/show')
            ->where('import.summary.create', 1)
            ->where('rows.0.shown.name', 'Toor dal')
            ->where('rows.0.shown.item_id', $this->dal->id)
            ->where('rows.0.shown.pack', 'bag (30 kg)')
            ->where('rows.0.shown.price_paise', 150_000)
            ->where('rows.0.shown.variants.0.barcode', pkEan('890123456781')));

    // A packs import is never shown as an items one.
    $this->actingAs($this->admin)->get(route('imports.items.show', $import->id))->assertNotFound();

    $this->actingAs($this->admin)->post(route('imports.packs.confirm', $import->id))->assertSessionHasNoErrors();
    Queue::assertPushed(RunImport::class);

    $this->actingAs($accountant)->get(route('imports.packs.index'))->assertForbidden();
});
