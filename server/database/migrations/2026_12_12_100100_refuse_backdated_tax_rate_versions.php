<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A tax rate's later version takes effect today or later (ADR 0026 §3 and
 * its amendment): the database refuses an INSERT into tax_rate_versions
 * dated before today in India, unless it is the rate's first version. The
 * service checks the same; this holds for the owner too, and while cPanel's
 * re-grant is in place (ADR 0021).
 *
 * Every insert first locks the rate's row, so two inserts for one rate are
 * taken one after the other and a "first version" can't race another.
 * Invoker's rights, so row-level security applies to what it reads; the
 * runtime user already has UPDATE on tax_rates, which FOR UPDATE needs.
 *
 * Expand-only: the previous release never inserts such a version either.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.reject_backdated_tax_rate_version() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                today date := (pg_catalog.now() AT TIME ZONE 'Asia/Kolkata')::date;
            BEGIN
                PERFORM 1 FROM public.tax_rates
                    WHERE id = NEW.tax_rate_id AND tenant_id = NEW.tenant_id
                    FOR UPDATE;

                IF NEW.effective_from < today AND EXISTS (
                    SELECT 1 FROM public.tax_rate_versions
                    WHERE tenant_id = NEW.tenant_id AND tax_rate_id = NEW.tax_rate_id
                ) THEN
                    RAISE EXCEPTION 'a later version of tax rate % takes effect today or later', NEW.tax_rate_id
                        USING ERRCODE = 'insufficient_privilege';
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.reject_backdated_tax_rate_version() FROM PUBLIC');
        DB::statement('CREATE TRIGGER tax_rate_versions_not_backdated BEFORE INSERT ON public.tax_rate_versions FOR EACH ROW EXECUTE PROCEDURE public.reject_backdated_tax_rate_version()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER tax_rate_versions_not_backdated ON public.tax_rate_versions');
        DB::statement('DROP FUNCTION public.reject_backdated_tax_rate_version()');
    }
};
