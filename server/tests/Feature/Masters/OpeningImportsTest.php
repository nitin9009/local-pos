<?php

declare(strict_types=1);

use App\Accounting\DraftLine;
use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Accounting\VoucherDraft;
use App\Authorization\RolePermissions;
use App\Business\CompanyService;
use App\Imports\Imports;
use App\Imports\OpeningBalanceImport;
use App\Items\ItemService;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Item;
use App\Models\ItemVariant;
use App\Models\Party;
use App\Models\Role;
use App\Models\StockMove;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherLine;
use App\Parties\PartyService;
use App\Settings\Gstin;
use App\Stock\OpeningStock;
use App\Support\FieldErrors;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Opening stock and party opening balances from CSV files (ADR 0033,
 * amendment of 20 Dec 2026): checked first with nothing posted, each
 * problem by line and column; one voucher per branch or company, in parts
 * of up to 500 lines, posted through OpeningStock and PostingService with
 * the import's ID in their audit; a refused part stops the import, and
 * Carry on posts it once put right; a tick to add to opening entries
 * already there; values only for those who may see costs; and a fixed
 * number of queries.
 *
 * The books begin on 1 Apr 2026. Toor dal is counted in kg at a saved cost
 * of ₹120, in bags of 30 kg; the cotton shirt in pieces, sizes M (₹400)
 * and L (₹450); neem soap has no saved cost; alteration is a service.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00', 'Asia/Kolkata'));
    Queue::fake();

    $this->tenant = tenantWithRoles('Opening import shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create();
    $this->keeper = User::factory()->create();
    $this->imports = app(Imports::class);

    $set = $this->context->run($this->tenant, function (): array {
        giveRole($this->owner, 'admin', owner: true);
        $companies = app(CompanyService::class);
        $company = $companies->create($this->owner, ['name' => 'Asha Stores', 'state_code' => '27']);
        $gwalior = $companies->createBranch($this->owner, $company, 'Gwalior', 'GWL');
        $indore = $companies->createBranch($this->owner, $company, 'Indore', 'IND');
        // stock.adjust at Gwalior only, without seeing costs.
        giveRole($this->keeper, oiRole('Stock counter', ['stock.adjust']), $gwalior);

        $items = app(ItemService::class);
        $dal = oiItem($this->owner, 'Toor dal', 'kg', 12_000, 'DAL-1');
        $bag = $items->addPack($this->owner, $dal, Unit::query()->where('system_key', 'bag')->sole(), '30', 'both', null);
        $items->addBarcode($this->owner, oiVariant($dal), '8901234567807', $bag);
        $shirt = oiItem($this->owner, 'Cotton shirt', 'pcs', 40_000, 'SH-M');
        $large = $items->addVariant($this->owner, $shirt, ['sku' => 'SH-L', 'options' => ['Size' => 'L'], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => 45_000], ['Size' => 'M']);

        return [
            'company' => $company,
            'gwalior' => $gwalior,
            'indore' => $indore,
            'dal' => $dal,
            'bag' => $bag,
            'shirt' => $shirt,
            'large' => $large,
            'soap' => oiItem($this->owner, 'Neem soap', 'pcs', null, null, 'goods', '8901234567890'),
            'service' => oiItem($this->owner, 'Alteration', 'nos', 10_000, null, 'service'),
        ];
    });

    foreach ($set as $name => $value) {
        $this->{$name} = $value;
    }
});

const OI_STOCK = 'branch,sku,barcode,item,option1_name,option1_value,quantity,unit,rate';

const OI_BALANCES = 'company,gstin,name,phone,amount,dr_cr';

/** @param  list<string>  $lines */
function oiCsv(string $header, array $lines): string
{
    return $header."\r\n".implode("\r\n", $lines)."\r\n";
}

/** Saves every chunk of a confirmed import, as the queued job does. */
function oiRun(Import $import): Import
{
    while (app(Imports::class)->runChunk($import->id)) {
        // Next chunk.
    }

    return $import->refresh();
}

function oiItem(User $owner, string $name, string $unit, ?int $cost, ?string $sku = null, string $kind = 'goods', ?string $barcode = null): Item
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
    ], ['sku' => $sku, 'options' => [], 'mrp_paise' => 60_000, 'sale_price_paise' => 50_000, 'cost_paise' => $cost], $barcode);
}

function oiVariant(Item $item): ItemVariant
{
    return ItemVariant::query()->where('item_id', $item->id)->where('is_default', true)->sole();
}

/** @param  list<string>  $permissions */
function oiRole(string $name, array $permissions, string $scope = Role::SCOPE_BRANCH): Role
{
    $role = Role::query()->create(['name' => $name, 'level' => 3, 'scope_type' => $scope, 'limits' => roleLimits()]);
    RolePermissions::insert($role, $permissions);

    return $role->load('permissions');
}

function oiGstin(string $first14): string
{
    return $first14.Gstin::checkCharacter($first14);
}

function oiAccount(Company $company, string $key): Account
{
    return Account::query()->where('company_id', $company->id)->where('system_key', $key)->sole();
}

/** @return list<array{0: int|null, 1: string|null}> each problem's line and column */
function oiProblems(Import $import): array
{
    return array_map(fn (array $error): array => [$error['line'], $error['column']], $import->errors ?? []);
}

/** @return list<array<string, mixed>> */
function oiAudit(string $action): array
{
    return DB::table('audit_log')->where('action', $action)->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'context' => json_decode((string) $row->context, true),
            'new' => json_decode((string) $row->new_values, true),
        ])->all();
}

it('checks opening stock by SKU, pack barcode, name and options, and pack unit, posts nothing until confirmed, then posts one voucher per branch through OpeningStock', function () {
    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->owner, 'opening_stock', 'C:\\shop\\opening.csv', oiCsv(OI_STOCK, [
            // 12.5 kg at the saved ₹120 a kg.
            'GWL,dal-1,,,,,12.5,,',
            // Two bags by the bag's barcode: 60 kg at the saved cost.
            'GWL,,8901234567807,,,,2,,',
            // Size L by name and options, at a typed ₹500 a piece.
            'gwl,,,Cotton Shirt,Size,L,3,pcs,500',
            // One bag at a typed ₹3,000 a bag.
            'IND,,,Toor dal,,,1,bag,"3,000"',
        ]));

        expect($import->status)->toBe(Import::STATUS_READY)
            ->and($import->record_count)->toBe(2)
            ->and($import->summary)->toEqual([
                'create' => 2,
                'skip' => 0,
                'differ' => 0,
                'new' => [],
                'notes' => [],
                'totals' => [
                    ['branch' => 'Gwalior', 'code' => 'GWL', 'company' => 'Asha Stores', 'lines' => 3, 'saved_cost' => 2, 'again' => 0, 'value_paise' => 1_020_000],
                    ['branch' => 'Indore', 'code' => 'IND', 'company' => 'Asha Stores', 'lines' => 1, 'saved_cost' => 0, 'again' => 0, 'value_paise' => 300_000],
                ],
            ])
            ->and(Voucher::query()->count())->toBe(0);

        $rows = ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get();
        $gwalior = $rows[0]->data;

        expect($rows->map(fn (ImportRow $row): array => [$row->first_line, $row->last_line, $row->status])->all())->toBe([[2, 4, 'pending'], [5, 5, 'pending']])
            ->and($gwalior['narration'] ?? null)->toBe('Imported from opening.csv')
            ->and(Str::isUuid((string) ($gwalior['entry_id'] ?? '')))->toBeTrue()
            ->and(array_map(fn (array $line): array => [$line['line'], $line['quantity_shown'], $line['base_shown'], $line['value_paise'], $line['saved_cost']], $gwalior['lines'] ?? []))->toBe([
                [2, '12.5 kg', '12.5 kg', 150_000, true],
                [3, '2 bag', '60 kg', 720_000, true],
                [4, '3 pcs', '3 pcs', 150_000, false],
            ]);

        $this->imports->confirm($this->owner, $import);
        $import = oiRun($import);
        $vouchers = Voucher::query()->where('kind', 'opening_stock')->orderBy('total_paise')->get();

        expect($import->status)->toBe(Import::STATUS_DONE)
            ->and([$import->created_count, $import->skipped_count, $import->failed_count])->toBe([2, 0, 0])
            ->and($vouchers->map(fn (Voucher $v): array => [$v->total_paise, $v->narration, $v->posting_date->toDateString(), $v->source_type])->all())->toBe([
                [300_000, 'Imported from opening.csv', '2026-04-01', 'opening_stock'],
                [1_020_000, 'Imported from opening.csv', '2026-04-01', 'opening_stock'],
            ])
            ->and(ImportRow::query()->where('import_id', $import->id)->orderBy('position')->pluck('record_id')->all())->toBe([$vouchers[1]->id, $vouchers[0]->id])
            ->and((string) StockMove::query()->where('variant_id', oiVariant($this->dal)->id)->sum('quantity'))->toBe('102.500')
            ->and((int) VoucherLine::query()->where('account_id', oiAccount($this->company, 'opening_difference')->id)->sum('credit_paise'))->toBe(1_320_000)
            ->and(collect(oiAudit('voucher.posted'))->pluck('context.import_id')->unique()->all())->toBe([$import->id]);

        // The narration and the voucher number are the books'; the audit says which file.
        expect(oiAudit('import.completed')[0]['new'] ?? null)->toEqual(['kind' => 'opening_stock', 'created' => 2, 'skipped' => 0, 'failed' => 0]);
    });
});

it('lists each opening stock problem by line and column, and posts nothing', function () {
    $this->context->run($this->tenant, function () {
        $import = $this->imports->upload($this->owner, 'opening_stock', 'bad.csv', oiCsv(OI_STOCK, [
            ',DAL-1,,,,,1,,',
            'XYZ,DAL-1,,,,,1,,',
            'GWL,NOPE,,,,,1,,',
            'GWL,,,Cotton shirt,,,1,,',
            'GWL,,,Alteration,,,1,,',
            'GWL,,,Neem soap,,,1,,',
            'GWL,DAL-1,,,,,1.2345,,',
            'GWL,SH-M,,,,,1.5,,',
            'GWL,DAL-1,,,,,1,box,',
            'GWL,,,,,,1,,',
        ]));

        expect($import->status)->toBe(Import::STATUS_INVALID)
            ->and(oiProblems($import))->toBe([
                [2, 'branch'],
                [3, 'branch'],
                [4, 'sku'],
                [5, 'option1_name'],
                [6, 'item'],
                [7, 'rate'],
                [8, 'quantity'],
                [9, 'quantity'],
                [10, 'unit'],
                [11, 'sku'],
            ])
            ->and(collect($import->errors)->pluck('message')->all())->toContain(
                'Write the branch’s code, such as GWL: this business has more than one branch.',
                'No branch in use has the code “XYZ”.',
                'No item has the SKU “NOPE”.',
                '“Cotton shirt” has variants. Add the options of the one you mean, such as Size and M, or write its sku.',
                '“Alteration” is a service, so it has no stock.',
                'No saved cost: add a rate, or set the item’s cost first.',
                '“box” isn’t a unit of “Toor dal”. Use kg, bag (30 kg).',
            )
            ->and(ImportRow::query()->where('import_id', $import->id)->count())->toBe(0);

        // An archived item is a problem too.
        app(ItemService::class)->archiveVariant($this->owner, $this->large);
        $archived = $this->imports->upload($this->owner, 'opening_stock', 'archived.csv', oiCsv(OI_STOCK, ['GWL,SH-L,,,,,1,,']));

        expect(oiProblems($archived))->toBe([[2, 'sku']])
            ->and($archived->errors[0]['message'] ?? null)->toBe('“Cotton shirt” is archived. Restore it, or leave this line out.');
    });
});

it('refuses a rate without cost visibility, a branch without stock.adjust, and a locked first day, linking to Financial years', function () {
    $this->context->run($this->tenant, function () {
        $rate = $this->imports->upload($this->keeper, 'opening_stock', 'rate.csv', oiCsv(OI_STOCK, ['GWL,DAL-1,,,,,1,,100']));
        $elsewhere = $this->imports->upload($this->keeper, 'opening_stock', 'indore.csv', oiCsv(OI_STOCK, ['IND,DAL-1,,,,,1,,', 'IND,SH-M,,,,,1,,']));
        // Without a rate, the keeper gets the saved cost, as on the page.
        $saved = $this->imports->upload($this->keeper, 'opening_stock', 'saved.csv', oiCsv(OI_STOCK, ['GWL,DAL-1,,,,,1,,']));

        expect(oiProblems($rate))->toBe([[null, 'rate']])
            ->and(oiProblems($elsewhere))->toBe([[2, 'branch']])
            ->and($elsewhere->errors[0]['message'] ?? null)->toStartWith('You need the permission')
            ->and($saved->status)->toBe(Import::STATUS_READY)
            ->and($saved->summary['totals'][0]['value_paise'] ?? null)->toBe(12_000);

        app(FinancialYears::class)->lock($this->owner, $this->company, '2026-04-30');
        $locked = $this->imports->upload($this->owner, 'opening_stock', 'locked.csv', oiCsv(OI_STOCK, ['GWL,DAL-1,,,,,1,,', 'GWL,SH-M,,,,,1,,']));

        expect($locked->errors)->toEqual([[
            'line' => 2,
            'column' => 'branch',
            'message' => 'The books of Asha Stores are locked on the day they begin, so opening entries can’t be added. Unlock them in Financial years, then check the file again.',
            'help' => 'financial_years',
        ]]);
    });
});

it('counts lines adding to opening stock already there, and confirms them only with a tick', function () {
    $this->context->run($this->tenant, function () {
        app(OpeningStock::class)->post($this->owner, $this->gwalior, (string) Str::uuid7(), [
            ['variant_id' => oiVariant($this->dal)->id, 'quantity' => '5', 'pack_id' => null, 'rate' => ''],
        ]);

        $import = $this->imports->upload($this->owner, 'opening_stock', 'again.csv', oiCsv(OI_STOCK, ['GWL,DAL-1,,,,,1,,', 'IND,DAL-1,,,,,1,,', 'GWL,SH-M,,,,,1,,']));

        expect($import->summary['notes'] ?? null)->toBe(['again' => 1])
            ->and(array_column($import->summary['totals'] ?? [], 'again'))->toBe([1, 0])
            ->and(Imports::addsToExisting($import))->toBe(1);

        try {
            $this->imports->confirm($this->owner, $import);
            $this->fail('Confirmed without the tick.');
        } catch (FieldErrors $e) {
            expect($e->errors)->toBe(['acknowledge' => 'Tick the box to say you mean to add to the opening entries already there.']);
        }

        expect($import->refresh()->status)->toBe(Import::STATUS_READY);

        $this->imports->confirm($this->owner, $import, acknowledged: true);

        expect(oiAudit('import.confirmed')[0]['new']['adds_to_existing'] ?? null)->toBe(1)
            ->and(oiRun($import)->status)->toBe(Import::STATUS_DONE)
            ->and((string) StockMove::query()->where('variant_id', oiVariant($this->dal)->id)->sum('quantity'))->toBe('7.000');
    });
});

it('posts a branch of more than 500 lines in parts, stops at a refused part with nothing of it posted, and carries on once put right', function () {
    $this->context->run($this->tenant, function () {
        $lines = array_fill(0, 500, 'GWL,DAL-1,,,,,1,,');
        $lines[] = 'GWL,SH-L,,,,,2,,';
        $import = $this->imports->upload($this->owner, 'opening_stock', 'big.csv', oiCsv(OI_STOCK, $lines));
        $rows = ImportRow::query()->where('import_id', $import->id)->orderBy('position')->get();

        expect($rows->map(fn (ImportRow $row): array => [$row->first_line, $row->last_line, $row->data['narration'] ?? null, count($row->data['lines'] ?? [])])->all())->toBe([
            [2, 501, 'Imported from big.csv, part 1 of 2', 500],
            [502, 502, 'Imported from big.csv, part 2 of 2', 1],
        ]);

        // Archived after the check: the second part is refused as it is posted.
        app(ItemService::class)->archiveVariant($this->owner, $this->large);
        $this->imports->confirm($this->owner, $import);
        $import = oiRun($import);
        $second = $rows[1]->refresh();

        expect($import->status)->toBe(Import::STATUS_STOPPED)
            ->and($import->created_count)->toBe(1)
            ->and($import->stopped_because)->toStartWith('Lines 502 to 502 weren’t posted, and nothing of them was saved: Line 502: “Cotton shirt” is archived.')
            ->and($second->status)->toBe(ImportRow::STATUS_PENDING)
            ->and($second->message)->toStartWith('Line 502:')
            ->and(Voucher::query()->where('kind', 'opening_stock')->count())->toBe(1)
            ->and(StockMove::query()->where('variant_id', $this->large->id)->count())->toBe(0);

        app(ItemService::class)->restoreVariant($this->owner, $this->large->refresh());
        $this->imports->carryOn($this->owner, $import);
        $import = oiRun($import);

        expect($import->status)->toBe(Import::STATUS_DONE)
            ->and($import->created_count)->toBe(2)
            ->and($second->refresh()->message)->toBeNull()
            ->and(Voucher::query()->where('kind', 'opening_stock')->count())->toBe(2)
            ->and(Voucher::query()->where('kind', 'opening_stock')->pluck('narration')->sort()->values()->all())->toBe(['Imported from big.csv, part 1 of 2', 'Imported from big.csv, part 2 of 2'])
            ->and((string) StockMove::query()->where('variant_id', $this->large->id)->sum('quantity'))->toBe('2.000');

        // Running again posts nothing twice.
        expect($this->imports->runChunk($import->id))->toBeFalse()
            ->and(Voucher::query()->count())->toBe(2);
    });
});

it('checks party opening balances by GSTIN, name and phone, or exact name, then posts one voucher per company on Customers and Suppliers', function () {
    $this->context->run($this->tenant, function () {
        $parties = app(PartyService::class);
        $mumbai = $parties->create($this->owner, ['name' => 'QA Mumbai Traders', 'is_customer' => true, 'is_supplier' => true, 'registration_type' => 'regular', 'gstin' => oiGstin('27AAACM1234A1Z')]);
        $bengaluru = $parties->create($this->owner, ['name' => 'QA Import Bengaluru Traders', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'regular', 'gstin' => oiGstin('29AAACB1234A1Z')]);
        $ravi = $parties->create($this->owner, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer', 'phone' => '9812345621']);
        $parties->create($this->owner, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer', 'phone' => '9876543210']);
        $local = $parties->create($this->owner, ['name' => 'QA Import Local Supplier', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered']);

        $import = $this->imports->upload($this->owner, 'opening_balances', 'balances.csv', oiCsv(OI_BALANCES, [
            ','.strtolower((string) $mumbai->gstin).',,,"5,000",Dr',
            ','.$bengaluru->gstin.',,,2500.50,Cr',
            ',,Ravi Kumar,98123 45621,1200,dr',
            'Asha Stores,,QA Import Local Supplier,,800,Credit',
        ]));

        expect($import->status)->toBe(Import::STATUS_READY)
            ->and($import->summary['totals'] ?? null)->toEqual([
                ['company' => 'Asha Stores', 'lines' => 4, 'again' => 0, 'debit_paise' => 620_000, 'credit_paise' => 330_050],
            ])
            ->and(array_map(fn (array $line): array => [$line['line'], $line['party'], $line['account'], $line['side'], $line['paise']], ImportRow::query()->where('import_id', $import->id)->sole()->data['lines'] ?? []))->toBe([
                [2, 'QA Mumbai Traders', 'customers', 'dr', 500_000],
                [3, 'QA Import Bengaluru Traders', 'suppliers', 'cr', 250_050],
                [4, 'Ravi Kumar', 'customers', 'dr', 120_000],
                [5, 'QA Import Local Supplier', 'suppliers', 'cr', 80_000],
            ])
            // No phone is kept with the lines.
            ->and(json_encode(ImportRow::query()->where('import_id', $import->id)->sole()->data))->not->toContain('9812345621');

        $this->imports->confirm($this->owner, $import);
        $import = oiRun($import);
        $voucher = Voucher::query()->where('kind', 'opening')->sole();
        $lines = VoucherLine::query()->where('voucher_id', $voucher->id)->orderBy('line_no')->get();
        $customers = oiAccount($this->company, 'customers')->id;
        $suppliers = oiAccount($this->company, 'suppliers')->id;

        expect($import->status)->toBe(Import::STATUS_DONE)
            ->and([$voucher->source_type, $voucher->posting_date->toDateString(), $voucher->narration])->toBe(['opening_entry', '2026-04-01', 'Imported from balances.csv'])
            ->and($lines->map(fn (VoucherLine $line): array => [$line->account_id, $line->party_id, $line->debit_paise, $line->credit_paise])->all())->toBe([
                [$customers, $mumbai->id, 500_000, 0],
                [$suppliers, $bengaluru->id, 0, 250_050],
                [$customers, $ravi->id, 120_000, 0],
                [$suppliers, $local->id, 0, 80_000],
                // What is left over: Dr 6,200.00 less Cr 3,300.50.
                [oiAccount($this->company, 'opening_difference')->id, null, 0, 289_950],
            ])
            ->and(collect(oiAudit('voucher.posted'))->pluck('context.import_id')->all())->toBe([$import->id]);

        // A party that is both: Dr on Customers, Cr on Suppliers.
        expect(OpeningBalanceImport::account('dr', true, true))->toBe('customers')
            ->and(OpeningBalanceImport::account('cr', true, true))->toBe('suppliers')
            ->and(OpeningBalanceImport::account('cr', true, false))->toBe('customers')
            ->and(OpeningBalanceImport::account('dr', false, true))->toBe('suppliers');
    });
});

it('refuses party lines it can’t place without guessing, and companies the user may not post to', function () {
    $books = User::factory()->create();

    $this->context->run($this->tenant, function () use ($books) {
        $parties = app(PartyService::class);
        $bengaluru = $parties->create($this->owner, ['name' => 'QA Import Bengaluru Traders', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'regular', 'gstin' => oiGstin('29AAACB1234A1Z')]);
        $parties->create($this->owner, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer', 'phone' => '9812345621']);
        $parties->create($this->owner, ['name' => 'Ravi Kumar', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'consumer', 'phone' => '9876543210']);
        $parties->create($this->owner, ['name' => 'QA Import Local Supplier', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered']);
        $old = $parties->create($this->owner, ['name' => 'Old Traders', 'is_customer' => true, 'is_supplier' => false, 'registration_type' => 'unregistered']);
        $parties->archive($this->owner, $old);

        $import = $this->imports->upload($this->owner, 'opening_balances', 'bad.csv', oiCsv(OI_BALANCES, [
            ',,Ravi Kumar,,100,Dr',
            ',,Nobody,,100,Dr',
            ',ABC,,,100,Dr',
            ',,QA Import Local Supplier,,abc,Cr',
            ',,QA Import Local Supplier,,100,Both',
            ','.$bengaluru->gstin.',,,100,Cr',
            ','.$bengaluru->gstin.',,,200,Cr',
            ',,Old Traders,,100,Dr',
            ',,Ravi Kumar,99999 11111,100,Dr',
        ]));

        expect(oiProblems($import))->toBe([
            [2, 'name'],
            [3, 'name'],
            [4, 'gstin'],
            [5, 'amount'],
            [6, 'dr_cr'],
            [8, 'gstin'],
            [9, 'name'],
            [10, 'phone'],
        ])
            ->and(collect($import->errors)->pluck('message')->all())->toContain(
                'More than one customer or supplier has this name. Add their phone or GSTIN to say which.',
                'No customer or supplier has this name. Import customers and suppliers first, or check the spelling.',
                'Line 7 is the same party in the same company. Put its balance on one line.',
                'This party is archived. Restore it first, or leave this line out.',
            )
            // Refusals name no party.
            ->and(json_encode($import->errors, JSON_UNESCAPED_UNICODE))->not->toContain('Ravi Kumar');

        // With two companies, each line names one; a company without vouchers.post is refused.
        $beta = app(CompanyService::class)->create($this->owner, ['name' => 'Beta Traders', 'state_code' => '27']);
        giveRole($books, oiRole('Books', ['vouchers.post', 'accounts.view'], Role::SCOPE_COMPANY), $this->company);
        $two = $this->imports->upload($books, 'opening_balances', 'two.csv', oiCsv(OI_BALANCES, [
            ',,QA Import Local Supplier,,100,Cr',
            'Beta Traders,,QA Import Local Supplier,,100,Cr',
            'Gamma,,QA Import Local Supplier,,100,Cr',
        ]));

        expect(oiProblems($two))->toBe([[2, 'company'], [3, 'company'], [4, 'company']])
            ->and($two->errors[1]['message'] ?? null)->toStartWith('You need the permission')
            ->and($beta->name)->toBe('Beta Traders');

        // Without vouchers.post anywhere, the file isn't read at all.
        expect(fn () => $this->imports->upload($this->keeper, 'opening_balances', 'x.csv', oiCsv(OI_BALANCES, [',,QA Import Local Supplier,,100,Cr'])))
            ->toThrow(AuthorizationException::class);
    });
});

it('counts parties that already have an opening balance in the company, and confirms them only with a tick', function () {
    $this->context->run($this->tenant, function () {
        $party = app(PartyService::class)->create($this->owner, ['name' => 'QA Import Local Supplier', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered']);
        app(PostingService::class)->post($this->owner, $this->company, new VoucherDraft(
            kind: 'opening',
            sourceType: 'opening_entry',
            sourceId: (string) Str::uuid7(),
            documentDate: '',
            lines: [new DraftLine(oiAccount($this->company, 'suppliers')->id, 0, 10_000, $party->id)],
        ));

        $import = $this->imports->upload($this->owner, 'opening_balances', 'again.csv', oiCsv(OI_BALANCES, [',,QA Import Local Supplier,,100,Cr']));

        expect(Imports::addsToExisting($import))->toBe(1)
            ->and(fn () => $this->imports->confirm($this->owner, $import))->toThrow(FieldErrors::class);

        $this->imports->confirm($this->owner, $import, acknowledged: true);

        expect(oiRun($import)->status)->toBe(Import::STATUS_DONE)
            ->and((int) VoucherLine::query()->where('party_id', $party->id)->sum('credit_paise'))->toBe(20_000);
    });
});

it('checks opening entries in a fixed number of queries, however long the file', function () {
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
        foreach (range(1, 40) as $i) {
            app(PartyService::class)->create($this->owner, ['name' => "QA Party {$i}", 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered']);
        }

        $stock = fn (int $n): Closure => fn () => $this->imports->upload($this->owner, 'opening_stock', 'n.csv', oiCsv(OI_STOCK, [
            ...array_fill(0, $n, 'GWL,DAL-1,,,,,1,,'),
            ...array_fill(0, $n, 'IND,,8901234567807,,,,1,,'),
            ...array_fill(0, $n, 'GWL,,,Cotton shirt,Size,L,1,,'),
        ]));
        $balances = fn (int $n): Closure => fn () => $this->imports->upload($this->owner, 'opening_balances', 'n.csv', oiCsv(OI_BALANCES, [
            ...array_map(fn (int $i): string => "Asha Stores,,QA Party {$i},,{$i},Cr", range(1, $n)),
        ]));

        $few = [$count($stock(1)), $count($balances(2))];
        $many = [$count($stock(40)), $count($balances(40))];

        expect($many)->toBe($few);
    });
});

it('shows the pages behind each kind’s permission, values only to those who see costs, and confirms with the tick', function () {
    $this->actingAs($this->owner)->get(route('imports.opening_stock.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('imports/index')
            ->where('kind', 'opening_stock')
            ->where('canSeeCost', true)
            ->where('branchCodes', ['GWL (Gwalior)', 'IND (Indore)'])
            ->where('columns.0', ['key' => 'branch', 'required' => false]));

    $this->actingAs($this->owner)->get(route('imports.opening_balances.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('kind', 'opening_balances')->where('companyNames', ['Asha Stores'])->where('canSeeCost', false));

    expect(route('imports.opening_stock.index', absolute: false))->toBe('/imports/opening-stock');

    // The keeper may adjust stock, but not post opening balances.
    $this->actingAs($this->keeper)->get(route('imports.opening_balances.index'))->assertForbidden();

    $file = UploadedFile::fake()->createWithContent('opening.csv', oiCsv(OI_STOCK, ['GWL,DAL-1,,,,,2,,']));
    $response = $this->actingAs($this->keeper)->post(route('imports.opening_stock.store'), ['file' => $file]);
    $import = $this->context->run($this->tenant, fn (): Import => Import::query()->where('kind', 'opening_stock')->sole());
    $response->assertRedirect(route('imports.opening_stock.show', $import->id));

    $this->actingAs($this->keeper)->get(route('imports.opening_stock.show', $import->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('imports/show')
            ->where('canSeeCost', false)
            ->where('canUnlock', false)
            ->where('import.summary.totals.0.value_paise', null)
            ->where('import.summary.totals.0.lines', 1)
            ->where('rows.0.shown.value_paise', null)
            ->where('rows.0.shown.lines.0.value_paise', null)
            ->where('rows.0.shown.lines.0.base_quantity', '2 kg')
            ->where('rows.0.shown.lines.0.saved_cost', true));

    $this->actingAs($this->owner)->get(route('imports.opening_stock.show', $import->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canUnlock', true)
            ->where('import.summary.totals.0.value_paise', 24_000)
            ->where('rows.0.shown.lines.0.value_paise', 24_000)
            ->where('import.can_confirm', false));

    $this->actingAs($this->keeper)->post(route('imports.opening_stock.confirm', $import->id), ['acknowledge' => '1'])
        ->assertRedirect();

    expect($this->context->run($this->tenant, fn (): string => $import->refresh()->status))->toBe(Import::STATUS_RUNNING);
});

it('clears an opening balances file’s details a week after it finishes', function () {
    $this->context->run($this->tenant, function () {
        app(PartyService::class)->create($this->owner, ['name' => 'QA Import Local Supplier', 'is_customer' => false, 'is_supplier' => true, 'registration_type' => 'unregistered']);
        $import = $this->imports->upload($this->owner, 'opening_balances', 'balances.csv', oiCsv(OI_BALANCES, [',,QA Import Local Supplier,,100,Cr']));
        $this->imports->confirm($this->owner, $import);
        oiRun($import);

        $this->travel(8)->days();

        expect($this->imports->prune())->toBe(1)
            ->and(ImportRow::query()->where('import_id', $import->id)->sole()->data)->toBeNull()
            ->and($import->refresh()->contacts_cleared_at)->not->toBeNull();
    });
});
