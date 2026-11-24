<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The runtime user may only read `tenants` (ADR 0015).
 *
 * Tenants are created and changed only through two functions owned by the
 * schema owner, which only the runtime user may call. Each inserts or updates
 * exactly one tenant and nothing else, and there is no function to delete
 * one: tenants are suspended, never deleted. The application calls them
 * through App\Platform\Tenants\TenantService, which audits every change.
 *
 * SECURITY DEFINER with a pinned search path and fully qualified names, so a
 * caller can't redirect what they touch.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.platform_create_tenant(p_id uuid, p_name text, p_data jsonb)
                RETURNS SETOF public.tenants
                LANGUAGE sql
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
                INSERT INTO public.tenants (id, name, status, data, created_at, updated_at)
                VALUES (p_id, p_name, 'active', p_data, pg_catalog.now(), pg_catalog.now())
                RETURNING *
            $$
            SQL);

        DB::statement(<<<'SQL'
            CREATE FUNCTION public.platform_update_tenant(p_id uuid, p_name text, p_status text, p_data jsonb)
                RETURNS SETOF public.tenants
                LANGUAGE sql
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
                UPDATE public.tenants
                SET name = p_name, status = p_status, data = p_data, updated_at = pg_catalog.now()
                WHERE id = p_id
                RETURNING *
            $$
            SQL);

        DB::statement('REVOKE ALL ON FUNCTION public.platform_create_tenant(uuid, text, jsonb) FROM PUBLIC');
        DB::statement('REVOKE ALL ON FUNCTION public.platform_update_tenant(uuid, text, text, jsonb) FROM PUBLIC');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON public.tenants FROM {$runtime}");
            DB::statement("GRANT EXECUTE ON FUNCTION public.platform_create_tenant(uuid, text, jsonb) TO {$runtime}");
            DB::statement("GRANT EXECUTE ON FUNCTION public.platform_update_tenant(uuid, text, text, jsonb) TO {$runtime}");
        }
    }

    public function down(): void
    {
        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("GRANT INSERT, UPDATE, DELETE ON public.tenants TO {$runtime}");
        }

        DB::statement('DROP FUNCTION IF EXISTS public.platform_update_tenant(uuid, text, text, jsonb)');
        DB::statement('DROP FUNCTION IF EXISTS public.platform_create_tenant(uuid, text, jsonb)');
    }
};
