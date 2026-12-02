<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sign-up codes only through owner functions (ADR 0022, amendment of
 * 3 Dec 2026).
 *
 * device_enrolments is a platform table: a device presents its code before
 * anyone knows its tenant. These two functions are the only way the
 * runtime user will read or use it, so it can't list other businesses'
 * codes:
 *  - platform_device_enrolment(code_hash): the one usable code with that
 *    hash, if any (unused, not expired);
 *  - platform_claim_device_enrolment(id, device_id): uses the code up, once.
 *
 * Expand step: the runtime user keeps its table rights for now, because the
 * previous release still reads, updates and deletes the table directly.
 * The contract step (with PR-09b) revokes SELECT, UPDATE and DELETE.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.platform_device_enrolment(p_code_hash text)
                RETURNS TABLE (enrolment_id uuid, tenant_id uuid, counter_id uuid)
                LANGUAGE sql
                STABLE
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
                SELECT e.id, e.enrolment_tenant_id, e.counter_id
                FROM public.device_enrolments e
                WHERE e.code_hash = p_code_hash
                  AND e.used_at IS NULL
                  AND e.expires_at > pg_catalog.now()
            $$
            SQL);

        // Of two devices sending the same code at once, the second waits for
        // the first's row lock, then finds used_at set and gets false.
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.platform_claim_device_enrolment(p_enrolment_id uuid, p_device_id uuid)
                RETURNS boolean
                LANGUAGE plpgsql
                VOLATILE
                SECURITY DEFINER
                SET search_path = pg_catalog
            AS $$
            BEGIN
                UPDATE public.device_enrolments
                SET used_at = pg_catalog.now(), device_id = p_device_id, updated_at = pg_catalog.now()
                WHERE id = p_enrolment_id
                  AND used_at IS NULL
                  AND expires_at > pg_catalog.now();

                RETURN FOUND;
            END
            $$
            SQL);

        DB::statement('REVOKE ALL ON FUNCTION public.platform_device_enrolment(text) FROM PUBLIC');
        DB::statement('REVOKE ALL ON FUNCTION public.platform_claim_device_enrolment(uuid, uuid) FROM PUBLIC');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("GRANT EXECUTE ON FUNCTION public.platform_device_enrolment(text) TO {$runtime}");
            DB::statement("GRANT EXECUTE ON FUNCTION public.platform_claim_device_enrolment(uuid, uuid) TO {$runtime}");
        }
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.platform_claim_device_enrolment(uuid, uuid)');
        DB::statement('DROP FUNCTION IF EXISTS public.platform_device_enrolment(text)');
    }
};
