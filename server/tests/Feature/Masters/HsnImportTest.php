<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Tax\HsnCodes;
use App\Tax\HsnImport;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/*
 * The HSN/SAC library (ADR 0026 §5): hsn:import runs as the owner role, is
 * idempotent, retires codes that leave the master and never deletes, and
 * records every run in the platform audit chain. Suggested rates are only
 * suggestions, dated from 22 Sep 2025.
 *
 * The import writes on the owner's connection, which the test's own
 * transaction doesn't cover, so each test wraps it and rolls it back. No
 * test here writes the platform audit chain on the runtime connection
 * first (no users or tenants are made): it would hold the chain's lock.
 */

beforeEach(function () {
    $this->owner = DB::connection(HsnImport::CONNECTION);
    $this->owner->beginTransaction();
    $this->files = [base_path('tests/Fixtures/hsn/HSN_MSTR.csv'), base_path('tests/Fixtures/hsn/SAC_MSTR.csv')];
    $this->rates = base_path('tests/Fixtures/hsn/rates.csv');
    $this->codes = new HsnCodes(app('db'), HsnImport::CONNECTION);
});

afterEach(function () {
    $this->owner->rollBack();
});

function hsnImport(array $files, ?string $rates = null, bool $dryRun = false): array
{
    return app(HsnImport::class)->run($files, $rates, Actor::system(), $dryRun);
}

/** A CSV in the test's temporary directory. */
function hsnCsv(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'hsn').'.csv';
    file_put_contents($path, $contents);

    return $path;
}

function lastHsnRun(ConnectionInterface $owner): array
{
    $row = $owner->table('platform_audit_log')->where('action', 'hsn.imported')->orderByDesc('id')->first();

    return ['new' => json_decode((string) $row?->new_values, true), 'context' => json_decode((string) $row?->context, true)];
}

it('imports the master with leading zeros restored, prefixes stored, and SAC told from HSN', function () {
    $counts = hsnImport($this->files, $this->rates);

    expect($counts)->toMatchArray(['added' => 11, 'changed' => 0, 'retired' => 0, 'unchanged' => 0, 'suggestions' => 3]);

    $horses = $this->owner->table('hsn_codes')->where('code', '01012100')->first();
    expect($horses)->not->toBeNull()
        ->and($horses->chapter)->toBe('01')
        ->and($horses->heading)->toBe('0101')
        ->and($horses->subheading)->toBe('010121')
        ->and($horses->kind)->toBe('hsn')
        ->and($this->codes->find('101')['description'] ?? null)->toBe('LIVE HORSES, ASSES, MULES AND HINNIES')
        ->and($this->codes->find('995411')['kind'] ?? null)->toBe('sac');

    expect(array_column($this->codes->under('61'), 'code'))->toBe(['61', '6109', '61091000', '61099090'])
        ->and(array_column($this->codes->under('6109'), 'code'))->toBe(['6109', '61091000', '61099090'])
        ->and(array_column($this->codes->under('010121'), 'code'))->toBe(['010121', '01012100'])
        ->and($this->codes->under('abc'))->toBe([]);

    // Each run in the platform audit chain, with each file's checksum.
    $run = lastHsnRun($this->owner);
    expect($run['new'])->toEqual(['added' => 11, 'changed' => 0, 'retired' => 0, 'suggestions' => 3])
        ->and($run['context']['files'][0])->toEqual(['file' => 'HSN_MSTR.csv', 'sha256' => hash_file('sha256', $this->files[0])])
        ->and($run['context']['files'][2]['rates'] ?? null)->toBeTrue();
});

it('changes nothing when run again with the same files, and still records the run', function () {
    hsnImport($this->files, $this->rates);
    $before = $this->owner->table('hsn_codes')->orderBy('code')->get()->map(fn ($row) => (array) $row)->all();

    expect(hsnImport($this->files, $this->rates))->toMatchArray(['added' => 0, 'changed' => 0, 'retired' => 0, 'unchanged' => 11])
        ->and($this->owner->table('hsn_codes')->orderBy('code')->get()->map(fn ($row) => (array) $row)->all())->toBe($before)
        ->and($this->owner->table('platform_audit_log')->where('action', 'hsn.imported')->count())->toBe(2);
});

it('retires codes that leave the master, only of the kinds imported, and brings them back', function () {
    hsnImport($this->files, $this->rates);

    // A new HSN sheet without 61099090, and with a description changed.
    $smaller = hsnCsv("HSN_CD,HSN_Description\n1,LIVE ANIMALS; ANIMAL PRODUCTS\n101,\"LIVE HORSES, ASSES, MULES AND HINNIES\"\n10121,Pure-bred breeding animals\n1012100,Horses\n61,ARTICLES OF APPAREL\n6109,\"T-SHIRTS, SINGLETS AND OTHER VESTS, KNITTED OR CROCHETED\"\n61091000,Of cotton\n");

    expect(hsnImport([$smaller]))->toMatchArray(['added' => 0, 'changed' => 1, 'retired' => 1, 'unchanged' => 6]);

    // Never deleted; the SAC codes, not in this run, are left alone.
    expect($this->owner->table('hsn_codes')->count())->toBe(11)
        ->and($this->codes->find('61099090')['retired'] ?? null)->toBeTrue()
        ->and(array_column($this->codes->under('6109'), 'code'))->toBe(['6109', '61091000'])
        ->and($this->codes->find('9954')['retired'] ?? null)->toBeFalse()
        // Without a rates file, suggestions stay as they were.
        ->and($this->codes->suggestion('61091000')['rate'] ?? null)->toBe('5');

    expect(hsnImport($this->files))->toMatchArray(['added' => 0, 'changed' => 2, 'retired' => 0])
        ->and($this->codes->find('61099090')['retired'] ?? null)->toBeFalse();
});

it('offers the nearest suggested rate, with its source and date, and nothing more', function () {
    hsnImport($this->files, $this->rates);

    expect($this->codes->suggestion('61091000'))->toBe(['code' => '61091000', 'rate' => '5', 'source' => 'Notification 9/2025-Central Tax (Rate)', 'effective_from' => '2025-09-22'])
        // Not its own: the heading's.
        ->and($this->codes->suggestion('61099090')['code'] ?? null)->toBe('6109')
        // An 8-digit code not in the master still finds its heading's.
        ->and($this->codes->suggestion('61093000')['code'] ?? null)->toBe('6109')
        ->and($this->codes->suggestion('01012100'))->toBeNull()
        ->and($this->codes->suggestion('995411')['rate'] ?? null)->toBe('18');

    // A later rates file without 6109 takes its suggestion away.
    $fewer = hsnCsv("code,rate,source,effective_from\n61091000,5,Notification 9/2025-Central Tax (Rate),2025-09-22\n");
    hsnImport($this->files, $fewer);
    expect($this->codes->suggestion('61099090'))->toBeNull()
        ->and($this->codes->suggestion('61091000')['rate'] ?? null)->toBe('5');
});

it('refuses bad files whole, naming the lines, and writes nothing', function () {
    $badCode = hsnCsv("HSN_CD,HSN_Description\n61,Apparel\n6A09,Not a code\n,No code\n");
    expect(fn () => hsnImport([$badCode]))->toThrow(InvalidArgumentException::class, '2 rows have no valid code, description or rate (line 3, line 4)');

    $noHeader = hsnCsv("Code number,Text\n61,Apparel\n");
    expect(fn () => hsnImport([$noHeader]))->toThrow(InvalidArgumentException::class, 'no "code" column');

    // Rates from before today's slabs, or for codes not in the master.
    $oldSlab = hsnCsv("code,rate,source,effective_from\n6109,12,Notification 1/2017,2017-07-01\n");
    expect(fn () => hsnImport($this->files, $oldSlab))->toThrow(InvalidArgumentException::class, 'line 2');

    $unknown = hsnCsv("code,rate,source,effective_from\n7208,18,Notification 9/2025,2025-09-22\n");
    expect(fn () => hsnImport($this->files, $unknown))->toThrow(InvalidArgumentException::class, 'codes that aren\'t in the master: 7208');

    expect($this->owner->table('hsn_codes')->count())->toBe(0)
        ->and($this->owner->table('platform_audit_log')->where('action', 'hsn.imported')->count())->toBe(0);
});

it('reports a dry run without writing', function () {
    $this->artisan('hsn:import', ['files' => $this->files, '--rates' => $this->rates, '--dry-run' => true])
        ->expectsOutputToContain('Dry run, nothing written: 11 added, 0 changed, 0 retired')
        ->assertSuccessful();

    expect($this->owner->table('hsn_codes')->count())->toBe(0);

    $this->artisan('hsn:import', ['files' => $this->files])
        ->expectsOutputToContain('11 added, 0 changed, 0 retired, 0 unchanged; 0 codes in use have a suggested rate.')
        ->assertSuccessful();

    $this->artisan('hsn:import', ['files' => [base_path('tests/Fixtures/hsn/missing.csv')]])
        ->expectsOutputToContain('Can\'t read')
        ->assertFailed();
});

it('skips with --if-changed when the last import used the same files, writing nothing and no audit entry', function () {
    $runs = fn (): int => $this->owner->table('platform_audit_log')->where('action', 'hsn.imported')->count();

    // Nothing imported yet: it runs.
    $this->artisan('hsn:import', ['files' => $this->files, '--if-changed' => true])
        ->expectsOutputToContain('11 added')
        ->assertSuccessful();
    expect($runs())->toBe(1);

    // The same files, in either order: skipped, and no entry.
    $this->artisan('hsn:import', ['files' => array_reverse($this->files), '--if-changed' => true])
        ->expectsOutputToContain('Skipped: the last import used these same files')
        ->assertSuccessful();
    expect($runs())->toBe(1);

    // A changed file, or one file fewer, or a rates file: it runs again.
    $changed = hsnCsv("HSN_CD,HSN_Description\n1,LIVE ANIMALS\n");
    copy($changed, $renamed = dirname($changed).'/HSN_MSTR.csv');
    $this->artisan('hsn:import', ['files' => [$renamed, $this->files[1]], '--if-changed' => true])
        ->expectsOutputToContain('retired')
        ->assertSuccessful();
    expect($runs())->toBe(2)
        ->and(app(HsnImport::class)->alreadyImported([$renamed, $this->files[1]], null))->toBeTrue()
        ->and(app(HsnImport::class)->alreadyImported([$renamed], null))->toBeFalse()
        ->and(app(HsnImport::class)->alreadyImported([$renamed, $this->files[1]], $this->rates))->toBeFalse();

    // Without the option, the same files still run and are recorded.
    $this->artisan('hsn:import', ['files' => [$renamed, $this->files[1]]])->assertSuccessful();
    expect($runs())->toBe(3);
});

it('reads the bundled master cleanly: every code, leading zeros restored, nothing refused', function () {
    $bundled = [base_path('database/data/hsn/HSN_MSTR.csv'), base_path('database/data/hsn/SAC_MSTR.csv')];

    $counts = hsnImport($bundled, null, dryRun: true);

    expect($counts['added'] + $counts['changed'] + $counts['unchanged'])->toBe(21_935 + 681)
        ->and($this->owner->table('platform_audit_log')->where('action', 'hsn.imported')->count())->toBe(0);
});

it('lets the runtime role only read the library', function () {
    expectSqlState('42501', fn () => DB::table('hsn_codes')->insert(['code' => '61', 'kind' => 'hsn', 'description' => 'x', 'chapter' => '61']));
    expectSqlState('42501', fn () => DB::table('hsn_codes')->where('code', '61')->update(['description' => 'x']));
    expect(DB::table('hsn_codes')->count())->toBeInt();
});
