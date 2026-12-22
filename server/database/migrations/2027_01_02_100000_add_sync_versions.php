<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Change tracking for the counter's pull (ADR 0038 §1, §6).
 *
 *  - public.sync_seq: one sequence for every synced row. The runtime user
 *    has no rights on it: only the trigger uses it, as its owner.
 *  - sync_seq and sync_xid on each synced table, added nullable and
 *    without a default, so PostgreSQL 10 doesn't rewrite the tables.
 *  - stamp_sync_version(), the sync_stamp trigger: on every insert and
 *    update, the next sync_seq and txid_current() (64-bit, epoch-safe).
 *  - Existing rows are stamped in batches, one business at a time (FORCE
 *    binds the owner too). tax_rate_versions_frozen refuses updates to
 *    versions in effect, for the owner too, so it is disabled for that
 *    alone, inside this migration's transaction.
 *  - Stamped once before the trigger exists and once after, for rows the
 *    running release wrote in between.
 *  - (tenant_id, sync_seq) and (tenant_id, sync_xid) indexes.
 *
 * Expand-only: the previous release neither reads nor writes the columns,
 * and the trigger stamps its writes. NOT NULL is a later contract step.
 */
return new class extends Migration
{
    private const TABLES = [
        'units', 'unit_conversions', 'tax_rates', 'tax_rate_versions', 'item_categories', 'brands', 'items',
        'item_variants', 'item_packs', 'item_barcodes', 'price_lists', 'price_list_prices', 'customer_groups', 'parties',
    ];

    private const BATCH = 1000;

    public function up(): void
    {
        DB::statement('CREATE SEQUENCE public.sync_seq');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE ALL ON SEQUENCE public.sync_seq FROM {$runtime}");
        }

        // Owner's rights, so the runtime user needs none on the sequence.
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.stamp_sync_version() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
            BEGIN
                NEW.sync_seq := pg_catalog.nextval('public.sync_seq'::pg_catalog.regclass);
                NEW.sync_xid := pg_catalog.txid_current();
                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.stamp_sync_version() FROM PUBLIC');

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE public.{$table} ADD COLUMN sync_seq bigint, ADD COLUMN sync_xid bigint");
        }

        $this->stampExisting();

        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER sync_stamp BEFORE INSERT OR UPDATE ON public.{$table} FOR EACH ROW EXECUTE PROCEDURE public.stamp_sync_version()");
        }

        $this->stampExisting();

        foreach (self::TABLES as $table) {
            DB::statement("CREATE INDEX {$table}_tenant_id_sync_seq_index ON public.{$table} (tenant_id, sync_seq)");
            DB::statement("CREATE INDEX {$table}_tenant_id_sync_xid_index ON public.{$table} (tenant_id, sync_xid)");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS sync_stamp ON public.{$table}");
            DB::statement("ALTER TABLE public.{$table} DROP COLUMN IF EXISTS sync_seq, DROP COLUMN IF EXISTS sync_xid");
        }

        DB::statement('DROP FUNCTION IF EXISTS public.stamp_sync_version()');
        DB::statement('DROP SEQUENCE IF EXISTS public.sync_seq');
    }

    private function stampExisting(): void
    {
        $context = app(TenantContext::class);

        DB::statement('ALTER TABLE public.tax_rate_versions DISABLE TRIGGER tax_rate_versions_frozen');

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $context->run($tenant, function (): void {
                foreach (self::TABLES as $table) {
                    do {
                        $stamped = DB::update(<<<SQL
                            UPDATE public.{$table}
                            SET sync_seq = pg_catalog.nextval('public.sync_seq'::pg_catalog.regclass), sync_xid = pg_catalog.txid_current()
                            WHERE id IN (SELECT id FROM public.{$table} WHERE sync_seq IS NULL ORDER BY id LIMIT ?)
                            SQL, [self::BATCH]);
                    } while ($stamped > 0);
                }
            });
        }

        DB::statement('ALTER TABLE public.tax_rate_versions ENABLE TRIGGER tax_rate_versions_frozen');
    }
};
