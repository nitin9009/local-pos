<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The tenant picker's source: which tenants a user belongs to (ADR 0019).
 *
 * `memberships` keeps its tenant-only RESTRICTIVE policy (CLAUDE.md: new
 * policies may only narrow access). FORCE binds the owner too, so a SECURITY
 * DEFINER function can't read memberships across tenants either. Instead:
 *
 *  - user_tenant_directory (platform table) holds (user_id, tenant_id,
 *    status) and nothing else. The runtime user has NO rights on it.
 *  - A SECURITY DEFINER trigger on memberships keeps it in step. Memberships
 *    are never deleted (ADR 0018), so inserts and updates are enough.
 *  - public.platform_user_tenants(user_id) returns that user's active
 *    memberships in active tenants. Only the runtime user may call it, and
 *    the application passes the signed-in user's own ID (UserTenants).
 *
 * The backfill reads memberships across tenants, which FORCE forbids even
 * for the owner, so FORCE is lifted and restored within this migration's
 * transaction (ADR 0014 §10). Nothing else runs in between.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE public.user_tenant_directory (
                user_id uuid NOT NULL REFERENCES public.users (id) ON DELETE RESTRICT,
                tenant_id uuid NOT NULL REFERENCES public.tenants (id) ON DELETE RESTRICT,
                status varchar(15) NOT NULL,
                updated_at timestamptz NOT NULL,
                PRIMARY KEY (user_id, tenant_id)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE FUNCTION public.sync_user_tenant_directory()
                RETURNS trigger
                LANGUAGE plpgsql
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
            BEGIN
                INSERT INTO public.user_tenant_directory (user_id, tenant_id, status, updated_at)
                VALUES (NEW.user_id, NEW.tenant_id, NEW.status, pg_catalog.now())
                ON CONFLICT (user_id, tenant_id)
                DO UPDATE SET status = EXCLUDED.status, updated_at = EXCLUDED.updated_at;
                RETURN NULL;
            END
            $$
            SQL);

        DB::statement(<<<'SQL'
            CREATE TRIGGER memberships_sync_directory
                AFTER INSERT OR UPDATE OF status ON public.memberships
                FOR EACH ROW EXECUTE PROCEDURE public.sync_user_tenant_directory()
            SQL);

        DB::statement(<<<'SQL'
            CREATE FUNCTION public.platform_user_tenants(p_user_id uuid)
                RETURNS TABLE (tenant_id uuid, tenant_name varchar)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
                SELECT t.id, t.name
                FROM public.user_tenant_directory d
                JOIN public.tenants t ON t.id = d.tenant_id
                WHERE d.user_id = p_user_id
                  AND d.status = 'active'
                  AND t.status = 'active'
                ORDER BY t.name, t.id
            $$
            SQL);

        DB::statement('REVOKE ALL ON FUNCTION public.sync_user_tenant_directory() FROM PUBLIC');
        DB::statement('REVOKE ALL ON FUNCTION public.platform_user_tenants(uuid) FROM PUBLIC');

        // Backfill (ADR 0014 §10): FORCE off and on again inside this transaction.
        DB::statement('ALTER TABLE public.memberships NO FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            INSERT INTO public.user_tenant_directory (user_id, tenant_id, status, updated_at)
            SELECT user_id, tenant_id, status, pg_catalog.now() FROM public.memberships
            ON CONFLICT (user_id, tenant_id) DO NOTHING
            SQL);
        DB::statement('ALTER TABLE public.memberships FORCE ROW LEVEL SECURITY');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE ALL ON public.user_tenant_directory FROM {$runtime}");
            DB::statement("GRANT EXECUTE ON FUNCTION public.platform_user_tenants(uuid) TO {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('The tenant directory is not dropped; a rollback switches code, not schema.');
    }
};
