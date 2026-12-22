<?php

declare(strict_types=1);

use App\Database\Privileges\PrivilegeGuard;
use App\Database\TableGuards;
use App\Items\ItemCatalogueService;
use App\Models\Brand;
use App\Models\User;
use App\Sync\SyncTables;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/*
 * What a counter pulls is tracked in the database (ADR 0038): every synced
 * table carries sync_seq and sync_xid, its sync_stamp trigger and their
 * indexes, and is either archive-only or tombstoned, so no delete can go
 * unseen by the counters.
 */

/**
 * @return array<string, list<string>> table => its triggers
 */
function syncTriggersByTable(): array
{
    $byTable = [];

    foreach (DB::select(<<<'SQL'
        SELECT c.relname AS table_name, t.tgname AS trigger_name
        FROM pg_catalog.pg_trigger t
        JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
        JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND NOT t.tgisinternal
        SQL) as $row) {
        $byTable[$row->table_name][] = $row->trigger_name;
    }

    return $byTable;
}

it('lists every synced table as archive-only or tombstoned, never both or neither', function () {
    $tables = array_values(array_unique(array_column(SyncTables::PAYLOAD, 'table')));

    expect(SyncTables::TABLES)->toEqualCanonicalizing($tables)
        ->and(array_intersect(SyncTables::ARCHIVE_ONLY, SyncTables::TOMBSTONED))->toBe([])
        ->and(array_values(array_diff($tables, [...SyncTables::ARCHIVE_ONLY, ...SyncTables::TOMBSTONED])))->toBe([]);

    $triggers = syncTriggersByTable();

    // Archive-only: guard_delete refuses a delete, for the runtime user and a re-grant alike.
    foreach (SyncTables::ARCHIVE_ONLY as $table) {
        expect(TableGuards::NEVER_DELETE)->toContain($table)
            ->and($triggers[$table] ?? [])->toContain('guard_delete');
    }

    // Tombstoned: an AFTER DELETE trigger records what went (none yet; ADR 0038 §3).
    foreach (SyncTables::TOMBSTONED as $table) {
        expect($triggers[$table] ?? [])->toContain('sync_tombstone');
    }
});

it('gives every synced table its version columns, trigger and indexes', function () {
    $triggers = syncTriggersByTable();

    foreach (SyncTables::TABLES as $table) {
        $columns = collect(DB::select(
            "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name IN ('sync_seq', 'sync_xid') ORDER BY column_name",
            [$table],
        ))->mapWithKeys(fn (object $row): array => [$row->column_name => $row->data_type])->all();
        $indexes = collect(DB::select("SELECT indexdef FROM pg_catalog.pg_indexes WHERE schemaname = 'public' AND tablename = ?", [$table]))->pluck('indexdef')->implode("\n");

        expect($columns)->toBe(['sync_seq' => 'bigint', 'sync_xid' => 'bigint'], $table)
            ->and($triggers[$table] ?? [])->toContain('sync_stamp')
            ->and($indexes)->toContain("ON public.{$table} USING btree (tenant_id, sync_seq)")
            ->and($indexes)->toContain("ON public.{$table} USING btree (tenant_id, sync_xid)");
    }

    expect(PrivilegeGuard::TRIGGERS['sync_stamp'])->toBe(['function' => 'stamp_sync_version', 'tables' => SyncTables::TABLES]);
});

it('stamps every insert and update with the next sync_seq and its transaction, whatever the writer sends', function () {
    $tenant = tenantWithRoles('Stamp shop');
    $admin = User::factory()->withTwoFactor()->create();

    app(TenantContext::class)->run($tenant, function () use ($admin) {
        giveRole($admin, 'admin', owner: true);
        $brand = app(ItemCatalogueService::class)->createBrand($admin, 'Acme');
        $xid = (int) DB::selectOne('SELECT pg_catalog.txid_current() AS xid')->xid;
        $stamp = fn (): object => DB::selectOne('SELECT sync_seq, sync_xid FROM public.brands WHERE id = ?', [$brand->id]);
        $first = $stamp();

        expect((int) $first->sync_seq)->toBeGreaterThan(0)
            ->and((int) $first->sync_xid)->toBe($xid);

        // A writer can't choose its own stamp.
        DB::update('UPDATE public.brands SET sync_seq = 1, sync_xid = 1, name = ? WHERE id = ?', ['Acme Ltd', $brand->id]);
        $second = $stamp();

        expect((int) $second->sync_seq)->toBeGreaterThan((int) $first->sync_seq)
            ->and((int) $second->sync_xid)->toBe($xid)
            ->and(Brand::query()->whereKey($brand->id)->value('name'))->toBe('Acme Ltd');
    });
});

it('gives the runtime user no rights on the sync sequence', function () {
    expectSqlState('42501', fn () => DB::select("SELECT pg_catalog.nextval('public.sync_seq')"));
    expectSqlState('42501', fn () => DB::select('SELECT last_value FROM public.sync_seq'));
    expectSqlState('42501', fn () => DB::select("SELECT pg_catalog.setval('public.sync_seq', 1)"));
});
