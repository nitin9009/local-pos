<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Imports\Imports;
use App\Items\ItemService;
use App\Jobs\RunImport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerGroup;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\Role;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Settings\Gstin;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Importing items, customers and suppliers from CSV files (ADR 0033): a
 * check that saves nothing, every problem by line and column, records
 * already there skipped with what differs, confirming by the uploader
 * only, saving through the services in chunks with the import's ID in
 * their audit, carrying on after a stop, the rights each column needs,
 * never in support access, a fixed number of queries, and a parties
 * file's details cleared a week after it finishes.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Import shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, function () {
        // The business's own state: Maharashtra.
        $this->company = Company::factory()->create(['state_code' => '27']);
        giveRole($this->admin, 'admin', owner: true);
    });
    $this->imports = app(Imports::class);
});

/** @param  list<string>  $lines */
function impCsv(string $header, array $lines): string
{
    return $header."\r\n".implode("\r\n", $lines)."\r\n";
}

const IMP_ITEMS = 'name,unit,tax_rate,prices_include_tax,sale_price,mrp,sku,barcode,category,brand,option1_name,option1_value';

/** Saves every chunk of a confirmed import, as the queued job does. */
function impRun(Import $import): Import
{
    while (app(Imports::class)->runChunk($import->id)) {
        // Next chunk.
    }

    return $import->refresh();
}

function impGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

/** @return list<array<string, mixed>> */
function impAudit(string $action): array
{
    return DB::table('audit_log')->where('action', $action)->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'context' => json_decode((string) $row->context, true),
            'new' => json_decode((string) $row->new_values, true),
            'raw' => (string) $row->new_values.(string) $row->context,
        ])->all();
}

it('groups lines of the same name into one item, saves nothing before it is confirmed, then adds it through ItemService, audited with the import', function () {
    Queue::fake();

    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->admin, 'items', 'C:\\Users\\shop\\items.csv', impCsv(IMP_ITEMS, [
            'Cotton shirt,pcs,GST 5%,yes,699,799,SH-M,8901234567890,Shirts,Acme,Size,M',
            'Cotton shirt,pcs,GST 5%,yes,749,849,SH-L,,Shirts,Acme,Size,L',
            'Toor dal,kg,GST 5%,no,"1,250",,DAL-1,,Grocery,,,',
        ]));

        expect($import->status)->toBe(Import::STATUS_READY)
            ->and($import->file_name)->toBe('items.csv')
            ->and($import->sha256)->toHaveLength(64)
            ->and($import->line_count)->toBe(3)
            ->and($import->record_count)->toBe(2)
            ->and($import->summary)->toBe([
                'create' => 2,
                'skip' => 0,
                'differ' => 0,
                'new' => ['categories' => ['Shirts', 'Grocery'], 'brands' => ['Acme']],
                'notes' => [],
            ])
            ->and(ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get(['first_line', 'last_line', 'status'])->toArray())->toBe([
                ['first_line' => 2, 'last_line' => 3, 'status' => 'pending'],
                ['first_line' => 4, 'last_line' => 4, 'status' => 'pending'],
            ])
            ->and(Item::query()->count())->toBe(0)
            ->and(ItemCategory::query()->count())->toBe(0);

        $this->imports->confirm($this->admin, $import);

        Queue::assertPushed(RunImport::class, fn (RunImport $job): bool => $job->importId === $import->id && $job->tenantId === $this->tenant->id);
        expect(fn () => $this->imports->confirm($this->admin, $import->refresh()))
            ->toThrow(InvalidArgumentException::class, 'This import has already been confirmed.');

        $import = impRun($import);
        $shirt = Item::query()->where('name', 'Cotton shirt')->with('variants.barcodes', 'category', 'brand')->sole();
        $dal = Item::query()->where('name', 'Toor dal')->with('variants')->sole();

        expect($import->status)->toBe(Import::STATUS_DONE)
            ->and([$import->created_count, $import->skipped_count, $import->failed_count])->toBe([2, 0, 0])
            ->and($import->finished_at)->not->toBeNull()
            ->and($shirt->category?->name)->toBe('Shirts')
            ->and($shirt->brand?->name)->toBe('Acme')
            ->and($shirt->prices_include_tax)->toBeTrue()
            ->and($shirt->variants->sortBy('sale_price_paise')->map(fn (ItemVariant $v): array => [$v->sku, $v->options, $v->sale_price_paise, $v->mrp_paise, $v->barcodes->pluck('barcode')->all()])->values()->all())->toBe([
                ['SH-M', ['Size' => 'M'], 69_900, 79_900, ['8901234567890']],
                ['SH-L', ['Size' => 'L'], 74_900, 84_900, []],
            ])
            ->and($dal->prices_include_tax)->toBeFalse()
            ->and($dal->variants->sole()->sale_price_paise)->toBe(125_000)
            ->and(ImportRow::query()->where('import_id', $import->id)->pluck('status')->unique()->all())->toBe(['created']);

        // Each record is audited by its own service, with the import's ID;
        // the import's own entries hold names and counts, never values.
        $created = impAudit('item.created');
        $confirmed = impAudit('import.confirmed');
        $completed = impAudit('import.completed');

        expect($created)->toHaveCount(2)
            ->and(collect($created)->pluck('context.import_id')->unique()->all())->toBe([$import->id])
            ->and(collect(impAudit('item_category.created'))->pluck('context.import_id')->unique()->all())->toBe([$import->id])
            ->and($confirmed)->toHaveCount(1)
            ->and($confirmed[0]['new'])->toMatchArray(['kind' => 'items', 'file_name' => 'items.csv', 'lines' => 3, 'records' => 2])
            ->and($confirmed[0]['raw'])->not->toContain('Cotton')
            // jsonb keeps its own key order.
            ->and($completed[0]['new'])->toEqual(['kind' => 'items', 'created' => 2, 'skipped' => 0, 'failed' => 0]);
    });
});

it('lists every problem by line and column, and keeps no lines of a file with problems', function () {
    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->admin, 'items', 'items.csv', impCsv('name,kind,unit,tax_rate,prices_include_tax,sale_price,mrp,sku,barcode', [
            'Soap,food,pcs,GST 5%,yes,40,45,S-1,',
            'Oil,goods,litre-ish,GST 5%,yes,140,150,S-1,',
            'Tea,goods,pcs,GST 99%,maybe,abc,,T 1,8.90123E+12',
            'Salt,goods,pcs,GST 5%,yes,30,25,,8901234567891',
            ',goods,pcs,GST 5%,yes,10,,,',
        ]));

        $errors = collect($import->errors)->map(fn (array $e): string => $e['line'].':'.$e['column'])->all();

        expect($import->status)->toBe(Import::STATUS_INVALID)
            ->and($import->record_count)->toBe(0)
            ->and($import->summary)->toBeNull()
            ->and($errors)->toContain('2:kind', '3:unit', '4:tax_rate', '4:prices_include_tax', '4:sale_price', '4:sku', '4:barcode', '5:sale_price', '5:barcode', '6:name')
            ->and(collect($import->errors)->firstWhere('column', 'barcode')['message'] ?? '')->toContain('scientific notation')
            ->and(ImportRow::query()->where('import_id', $import->id)->count())->toBe(0)
            ->and(Item::query()->count())->toBe(0);
    });
});

it('skips items already there, saying which columns differ in the file, and never changes them', function () {
    Queue::fake();

    $this->context->run($this->tenant, function () {
        app(ItemService::class)->create($this->admin, [
            'name' => 'Cotton shirt',
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => 'SH-M', 'options' => [], 'mrp_paise' => 79_900, 'sale_price_paise' => 69_900]);

        $csv = impCsv('name,unit,tax_rate,prices_include_tax,sale_price,mrp,sku', [
            'Cotton shirt,pcs,GST 5%,yes,650,799,SH-M',
            'Toor dal,kg,GST 5%,no,125,,',
        ]);
        $first = $this->imports->upload($this->admin, 'items', 'items.csv', $csv);

        expect($first->summary)->toMatchArray(['create' => 1, 'skip' => 1, 'differ' => 1])
            ->and(ImportRow::query()->where('import_id', $first->id)->where('status', 'skip')->sole()->differs)->toBe(['sale_price']);

        $this->imports->confirm($this->admin, $first);
        $first = impRun($first);

        expect([$first->created_count, $first->skipped_count])->toBe([1, 1])
            ->and(ItemVariant::query()->where('sku', 'SH-M')->sole()->sale_price_paise)->toBe(69_900);

        // The same file again: everything is there now.
        $again = $this->imports->upload($this->admin, 'items', 'items-again.csv', $csv);

        expect($again->sha256)->toBe($first->sha256)
            ->and($again->summary)->toMatchArray(['create' => 0, 'skip' => 2]);
    });

    $this->actingAs($this->admin)
        ->get(route('imports.items.show', $this->context->run($this->tenant, fn () => Import::query()->where('file_name', 'items-again.csv')->sole()->id)))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('imports/show')
            ->where('import.status', 'ready')
            ->where('import.earlier.by', $this->admin->name)
            ->where('import.can_confirm', true)
            ->has('rows', 2));
});

it('refuses cost without cost visibility, confirming by anyone but the uploader, and support access altogether', function () {
    $clerk = User::factory()->create();

    $this->context->run($this->tenant, function () use ($clerk) {
        $role = app(RoleService::class)->create($this->admin, 'Stock clerk', 3, Role::SCOPE_COMPANY, ['items.manage'], roleLimits(['see_cost_and_margin' => false]));
        giveRole($clerk, $role, $this->company);

        $withCost = $this->imports->upload($clerk, 'items', 'items.csv', impCsv('name,unit,tax_rate,sale_price,cost', ['Soap,pcs,GST 5%,40,30']));

        expect($withCost->status)->toBe(Import::STATUS_INVALID)
            ->and($withCost->errors)->toHaveCount(1)
            ->and($withCost->errors[0])->toMatchArray(['line' => null, 'column' => 'cost']);

        // An empty cost column is no cost at all.
        $ready = $this->imports->upload($clerk, 'items', 'items.csv', impCsv('name,unit,tax_rate,sale_price,cost', ['Soap,pcs,GST 5%,40,']));
        expect($ready->status)->toBe(Import::STATUS_READY)
            ->and(fn () => $this->imports->confirm($this->admin, $ready))
            ->toThrow(AuthorizationException::class, 'Only the person who uploaded this file can confirm it.');

        $superAdmin = User::factory()->superAdmin()->create();
        $session = (new SupportSession)->forceFill(['id' => (string) Str::uuid7(), 'requested_by' => $superAdmin->id]);
        $elevation = (new SupportElevation)->forceFill(['id' => (string) Str::uuid7(), 'permissions' => ['items.manage']]);
        app(SupportContext::class)->start($session, [$elevation]);

        try {
            expect(fn () => $this->imports->upload($this->admin, 'items', 'items.csv', impCsv('name,unit,tax_rate,sale_price', ['Soap,pcs,GST 5%,40'])))
                ->toThrow(AuthorizationException::class, 'Support access never imports files.')
                ->and(fn () => $this->imports->confirm($clerk, $ready))
                ->toThrow(AuthorizationException::class, 'Support access never imports files.')
                ->and($this->imports->may($this->admin, 'items'))->toBeFalse();
        } finally {
            app(SupportContext::class)->clear();
        }
    });
});

it('imports customers and suppliers, each placed by its GSTIN or address, with new groups, and audits contact details by name only', function () {
    Queue::fake();
    $gstin = impGstin('27AAPFU0939F1Z');

    $this->context->run($this->tenant, function () use ($gstin) {
        $import = $this->imports->upload($this->admin, 'parties', 'parties.csv', impCsv('Name,Customer,Supplier,GSTIN,Phone,City,State,Customer group,Credit limit,Credit days', [
            "Sharma Traders,yes,no,{$gstin},,Pune,,Wholesale,\"50,000\",30",
            'Ravi Kumar,y,,,98123 45621,Indore,Madhya Pradesh,,,',
            'Gupta Supplies,no,yes,,,,,,,',
        ]));

        expect($import->status)->toBe(Import::STATUS_READY)
            ->and($import->summary)->toMatchArray(['create' => 3, 'new' => ['groups' => ['Wholesale']]]);

        $this->imports->confirm($this->admin, $import);
        $import = impRun($import);

        $sharma = Party::query()->where('name', 'Sharma Traders')->sole();
        $ravi = Party::query()->where('name', 'Ravi Kumar')->sole();
        $gupta = Party::query()->where('name', 'Gupta Supplies')->sole();

        expect($import->created_count)->toBe(3)
            ->and([$sharma->registration_type, $sharma->state_code, $sharma->credit_limit_paise, $sharma->credit_days])->toBe(['regular', '27', 5_000_000, 30])
            ->and($sharma->customer_group_id)->toBe(CustomerGroup::query()->where('name', 'Wholesale')->sole()->id)
            ->and([$ravi->registration_type, $ravi->state_code, $ravi->phone, $ravi->is_customer])->toBe(['unregistered', '23', '+919812345621', true])
            ->and([$gupta->state_code, $gupta->is_customer, $gupta->is_supplier])->toBe(['27', false, true]);

        $audit = impAudit('party.created');

        expect(collect($audit)->pluck('context.import_id')->unique()->all())->toBe([$import->id])
            ->and(implode('', array_column($audit, 'raw')))->not->toContain('9812345621');

        // Again: all three are there, by GSTIN, by name and phone, by name.
        $again = $this->imports->upload($this->admin, 'parties', 'parties.csv', impCsv('name,customer,supplier,gstin,phone', [
            "Sharma Traders,yes,no,{$gstin},",
            'Ravi Kumar,yes,,,9812345621',
            'Gupta Supplies,no,yes,,',
        ]));

        expect($again->summary)->toMatchArray(['create' => 0, 'skip' => 3]);
    });
});

it('refuses party lines it can’t place, and credit without the right for the whole business', function () {
    $manager = User::factory()->create();

    $this->context->run($this->tenant, function () use ($manager) {
        giveRole($manager, 'manager', Branch::factory()->create(['company_id' => $this->company->id]));

        $credit = $this->imports->upload($manager, 'parties', 'parties.csv', impCsv('name,customer,credit_limit', ['Sharma Traders,yes,"10,000"']));

        expect($credit->status)->toBe(Import::STATUS_INVALID)
            ->and($credit->errors[0])->toMatchArray(['line' => null, 'column' => 'credit_limit'])
            ->and($credit->errors[0]['message'])->toContain('for the whole business');

        $import = $this->imports->upload($this->admin, 'parties', 'parties.csv', impCsv('name,customer,supplier,registration,gstin,phone,state,pincode', [
            'No role,no,no,,,,,',
            'Wrong state,yes,,regular,'.impGstin('27AAPFU0939F1Z').',,Gujarat,',
            'Short phone,yes,,,,12345,,',
            'Abroad,yes,,overseas,,,,110001',
            'Excel phone,yes,,,,9.81234E+09,,',
            'Sharma Traders,yes,,,'.impGstin('29AAPFU0939F1Z').',,,',
            'Sharma Traders again,yes,,,'.impGstin('29AAPFU0939F1Z').',,,',
        ]));
        $errors = collect($import->errors)->map(fn (array $e): string => $e['line'].':'.$e['column'])->all();

        expect($errors)->toBe(['2:customer', '3:state', '4:phone', '5:pincode', '6:phone', '8:gstin'])
            ->and(collect($import->errors)->last()['message'] ?? '')->toBe('This GSTIN is also on line 7.')
            ->and(Party::query()->count())->toBe(0);
    });
});

it('saves a long file in chunks, queues itself until done, and carries on after a stop from where it got to', function () {
    Queue::fake();

    $this->context->run($this->tenant, function () {
        $lines = [];

        for ($n = 1; $n <= Imports::CHUNK + 1; $n++) {
            $lines[] = sprintf('Item %03d,pcs,GST 5%%,%d', $n, 10 + $n);
        }

        $import = $this->imports->upload($this->admin, 'items', 'many.csv', impCsv('name,unit,tax_rate,sale_price', $lines));
        $this->imports->confirm($this->admin, $import);

        // The first chunk, by the job: it queues itself for the rest.
        Queue::fake();
        (new RunImport($import->id, $this->tenant->id))->handle($this->imports);
        Queue::assertPushed(RunImport::class, 1);

        expect($import->refresh()->created_count)->toBe(Imports::CHUNK)
            ->and($import->status)->toBe(Import::STATUS_RUNNING)
            ->and(Imports::canCarryOn($import))->toBeFalse();

        // The job fails: the import stops, and can carry on.
        (new RunImport($import->id, $this->tenant->id))->failed(new RuntimeException('Lost the database'));

        expect($import->refresh()->status)->toBe(Import::STATUS_STOPPED)
            ->and($import->stopped_because)->toContain('carry on')
            ->and(impAudit('import.stopped'))->toHaveCount(1)
            ->and(fn () => $this->imports->runChunk($import->id))->not->toThrow(Throwable::class)
            ->and($import->refresh()->created_count)->toBe(Imports::CHUNK);

        Queue::fake();
        $this->imports->carryOn($this->admin, $import);
        Queue::assertPushed(RunImport::class, 1);
        expect(fn () => $this->imports->carryOn($this->admin, $import->refresh()))
            ->toThrow(InvalidArgumentException::class, 'This import isn’t stopped.');

        Queue::fake();
        (new RunImport($import->id, $this->tenant->id))->handle($this->imports);
        Queue::assertNotPushed(RunImport::class);

        expect($import->refresh()->status)->toBe(Import::STATUS_DONE)
            ->and($import->created_count)->toBe(Imports::CHUNK + 1)
            ->and(Item::query()->count())->toBe(Imports::CHUNK + 1)
            ->and(impAudit('import.carried_on'))->toHaveCount(1)
            ->and(impAudit('import.completed'))->toHaveCount(1);
    });
});

it('checks a file in a fixed number of queries, however long it is', function () {
    $count = function (Closure $work): int {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries++;
        });
        $work();

        return $queries;
    };

    $this->context->run($this->tenant, function () use ($count) {
        $items = fn (int $n): string => impCsv('name,unit,tax_rate,sale_price,mrp,sku,barcode,category,brand,option1_name,option1_value', array_map(
            fn (int $i): string => sprintf('Shirt %03d,pcs,GST 5%%,100,120,SKU-%03d,,Shirts,Acme,Size,M', $i, $i),
            range(1, $n),
        ));
        $parties = fn (int $n): string => impCsv('name,customer,phone,city,customer_group', array_map(
            fn (int $i): string => sprintf('Customer %03d,yes,98123%05d,Pune,Retail', $i, $i),
            range(1, $n),
        ));

        // Warm the caches a request fills once (roles, settings).
        $this->imports->upload($this->admin, 'items', 'warm.csv', $items(1));
        $this->imports->upload($this->admin, 'parties', 'warm.csv', $parties(1));

        $before = $count(fn () => $this->imports->upload($this->admin, 'items', 'few.csv', $items(5)));
        $after = $count(fn () => $this->imports->upload($this->admin, 'items', 'many.csv', $items(150)));
        expect($after)->toBe($before)->toBeLessThanOrEqual(30);

        $before = $count(fn () => $this->imports->upload($this->admin, 'parties', 'few.csv', $parties(5)));
        $after = $count(fn () => $this->imports->upload($this->admin, 'parties', 'many.csv', $parties(150)));
        expect($after)->toBe($before)->toBeLessThanOrEqual(20);
    });
});

it('expires checks not confirmed within a day, and clears a parties file’s details a week after it finishes', function () {
    Queue::fake();

    [$stale, $done] = $this->context->run($this->tenant, function (): array {
        $stale = $this->imports->upload($this->admin, 'items', 'items.csv', impCsv('name,unit,tax_rate,sale_price', ['Soap,pcs,GST 5%,40']));
        Import::query()->whereKey($stale->id)->update(['created_at' => now()->subHours(Imports::EXPIRES_HOURS + 1)]);

        expect(Imports::status($stale->refresh()))->toBe(Import::STATUS_EXPIRED)
            ->and(fn () => $this->imports->confirm($this->admin, $stale))
            ->toThrow(InvalidArgumentException::class, 'more than 24 hours old');

        $done = $this->imports->upload($this->admin, 'parties', 'parties.csv', impCsv('name,customer,phone', ['Ravi Kumar,yes,9812345621']));
        $this->imports->confirm($this->admin, $done);
        impRun($done);
        Import::query()->whereKey($done->id)->update(['updated_at' => now()->subDays(Imports::CONTACTS_KEPT_DAYS + 1)]);

        return [$stale, $done];
    });

    $this->artisan('imports:prune')->assertSuccessful();

    $this->context->run($this->tenant, function () use ($stale, $done) {
        expect($stale->refresh()->status)->toBe(Import::STATUS_EXPIRED)
            ->and(ImportRow::query()->where('import_id', $stale->id)->whereNotNull('data')->count())->toBe(0)
            ->and($done->refresh()->contacts_cleared_at)->not->toBeNull()
            ->and($done->status)->toBe(Import::STATUS_DONE)
            ->and(ImportRow::query()->where('import_id', $done->id)->whereNotNull('data')->count())->toBe(0)
            // The party itself stays.
            ->and(Party::query()->where('name', 'Ravi Kumar')->exists())->toBeTrue();
    });
});

it('uploads, shows and confirms through the pages, each behind its kind’s permission', function () {
    Queue::fake();
    $accountant = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($accountant, 'accountant'));

    $this->actingAs($this->admin)->get(route('imports.items.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('imports/index')
            ->where('kind', 'items')
            ->where('canImport', true)
            ->where('canSeeCost', true)
            ->where('columns.0', ['key' => 'name', 'required' => true])
            // The guide lists the rates as the item form does, and the units.
            ->where('taxRateNames', fn ($names): bool => collect($names)->contains('Exempt (0%)') && collect($names)->contains('GST 5%'))
            ->where('unitNames', fn ($units): bool => collect($units)->contains(fn (array $unit): bool => $unit['symbol'] === 'pcs'))
            ->has('recent', 0));

    $this->actingAs($this->admin)->post(route('imports.items.store'), [
        'file' => UploadedFile::fake()->createWithContent('items.csv', "name;unit;tax_rate;sale_price\nSoap;pcs;GST 5%;40\n"),
    ])->assertSessionHasErrors('file');
    expect(sessionError('file'))->toContain('separated by semicolons');

    $response = $this->actingAs($this->admin)->post(route('imports.items.store'), [
        'file' => UploadedFile::fake()->createWithContent('items.csv', impCsv('name,unit,tax_rate,sale_price', ['Soap,pcs,GST 5%,40'])),
    ]);
    $import = $this->context->run($this->tenant, fn () => Import::query()->where('status', Import::STATUS_READY)->sole());
    $response->assertRedirect(route('imports.items.show', $import->id));

    $this->actingAs($this->admin)->get(route('imports.items.show', $import->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('imports/show')
            ->where('import.status', 'ready')
            ->where('import.summary.create', 1)
            ->where('rows.0.shown.name', 'Soap')
            ->where('rows.0.shown.tax_rate', 'GST 5%'));

    // An items import is never shown or confirmed as a parties one.
    $this->actingAs($this->admin)->get(route('imports.parties.show', $import->id))->assertNotFound();
    $this->actingAs($this->admin)->post(route('imports.parties.confirm', $import->id))->assertNotFound();

    $this->actingAs($this->admin)->post(route('imports.items.confirm', $import->id))->assertSessionHasNoErrors();
    Queue::assertPushed(RunImport::class);

    // Items need items.manage; parties need parties.manage.
    $this->actingAs($accountant)->get(route('imports.items.index'))->assertForbidden();
    $this->actingAs($accountant)->get(route('imports.items.show', $import->id))->assertForbidden();
    $this->actingAs($accountant)->get(route('imports.parties.index'))->assertOk();
});

it('takes a tax rate as the item form lists it, refuses one name spelt two ways, in the file or against an item in use, and catches only Excel’s notation in a SKU', function () {
    $this->context->run($this->tenant, function () {
        app(ItemService::class)->create($this->admin, [
            'name' => 'Cotton Shirt',
            'kind' => 'goods',
            'category_id' => null,
            'brand_id' => null,
            'hsn_code' => null,
            'tax_rate_id' => TaxRate::query()->where('system_key', 'gst_5')->sole()->id,
            'base_unit_id' => Unit::query()->where('system_key', 'pcs')->sole()->id,
            'prices_include_tax' => true,
        ], ['sku' => null, 'options' => [], 'mrp_paise' => null, 'sale_price_paise' => 69_900]);

        $header = 'name,unit,tax_rate,sale_price,sku,option1_name,option1_value';
        $import = $this->imports->upload($this->admin, 'items', 'items.csv', impCsv($header, [
            'Soap,pcs,Exempt (0%),40,12E3,,',
            'Tea,pcs,GST 5%,10,,Size,S',
            'tea,pcs,GST 5%,10,,Size,M',
            'COTTON SHIRT,pcs,GST 5%,699,,,',
            'Excel,pcs,GST 5%,10,8.90123E+12,,',
        ]));
        $errors = collect($import->errors);

        expect($errors->map(fn (array $e): string => $e['line'].':'.$e['column'])->all())->toBe(['4:name', '5:name', '6:sku'])
            ->and($errors[0]['message'])->toBe('Lines 3 and 4 spell “Tea” differently: use one spelling.')
            ->and($errors[1]['message'])->toBe('There’s already an item “Cotton Shirt”, spelt differently. Use that spelling if this is the same item, or choose a different name.')
            ->and($errors[2]['message'])->toContain('scientific notation');

        // The label with today's rate, or the bare name in any case.
        $ready = $this->imports->upload($this->admin, 'items', 'items.csv', impCsv($header, [
            'Soap,pcs,Exempt (0%),40,12E3,,',
            'Oil,pcs,exempt,140,,,',
        ]));
        $exempt = TaxRate::query()->where('system_key', 'exempt')->sole()->id;

        expect($ready->status)->toBe(Import::STATUS_READY)
            ->and(ImportRow::query()->where('import_id', $ready->id)->orderBy('position')->get()->map(fn (ImportRow $row): array => [$row->data['item']['tax_rate_id'] ?? null, $row->data['variants'][0]['sku'] ?? null])->all())
            ->toBe([[$exempt, '12E3'], [$exempt, null]]);
    });
});

it('skips a party without a phone or GSTIN by its exact name, and adds one whose phone no party of its name has, saying so', function () {
    Queue::fake();

    $this->context->run($this->tenant, function () {
        $first = $this->imports->upload($this->admin, 'parties', 'parties.csv', impCsv('name,customer,supplier,phone', [
            'Ravi Kumar,yes,,98123 45621',
            'Gupta Supplies,,yes,',
        ]));
        $this->imports->confirm($this->admin, $first);
        impRun($first);

        $import = $this->imports->upload($this->admin, 'parties', 'parties-2.csv', impCsv('name,customer,supplier,phone', [
            // No phone: Ravi Kumar is there, whatever his phone.
            'Ravi Kumar,yes,,',
            // Another phone: another Ravi Kumar.
            'Ravi Kumar,yes,,90000 00001',
            // Gupta Supplies has no phone yet: the same party.
            'Gupta Supplies,,yes,98123 00000',
        ]));
        $rows = ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get();

        expect($import->summary)->toMatchArray(['create' => 1, 'skip' => 2, 'notes' => ['same_name' => 1]])
            ->and($rows->map(fn (ImportRow $row): array => [$row->status, $row->data['shown']['same_name'] ?? null, $row->differs])->all())->toBe([
                ['skip', false, ['phone']],
                ['pending', true, null],
                ['skip', false, ['phone']],
            ]);

        $this->imports->confirm($this->admin, $import);
        impRun($import);

        expect(Party::query()->where('name', 'Ravi Kumar')->orderBy('id')->pluck('phone')->all())->toBe(['+919812345621', '+919000000001']);
    });

    $this->actingAs($this->admin)
        ->get(route('imports.parties.show', $this->context->run($this->tenant, fn () => Import::query()->where('file_name', 'parties-2.csv')->sole()->id)))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('imports/show')
            ->where('import.summary.notes.same_name', 1)
            ->where('rows.1.shown.same_name', true));
});
