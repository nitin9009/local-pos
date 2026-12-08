<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Tenant masters (ADR 0026 §2, §3): units, fixed conversions, named tax
 * rates and their dated versions. All archived or superseded, never
 * deleted.
 *
 * A tax rate version in effect (dated today or earlier in India) can't be
 * changed: tax_rate_versions_frozen refuses it, for the owner too, and holds
 * while cPanel's re-grant is in place (ADR 0021). Changing the past would
 * change what older documents resolve to.
 *
 * Defaults for each business are installed by App\Masters\DefaultMasters
 * (TenantService::create, and permissions:sync for existing businesses),
 * not here: FORCE row-level security binds the owner too.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('units', function (Blueprint $table): void {
            $table->string('name', 50);
            $table->string('symbol', 10);
            $table->string('uqc_code', 3);
            $table->foreign('uqc_code')->references('code')->on('uqc_codes')->restrictOnDelete();
            $table->smallInteger('decimals')->default(0);
            $table->string('system_key', 40)->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            TenantSchema::unique($table, ['system_key']);
        });
        DB::statement('ALTER TABLE public.units ADD CONSTRAINT units_decimals_check CHECK (decimals BETWEEN 0 AND 3)');
        DB::statement('CREATE UNIQUE INDEX units_tenant_id_name_unique ON public.units (tenant_id, lower(name)) WHERE archived_at IS NULL');

        TenantSchema::create('unit_conversions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'from_unit_id', 'units');
            TenantSchema::foreignUuid($table, 'to_unit_id', 'units');
            $table->decimal('factor', 18, 6);
            $table->string('system_key', 40)->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            TenantSchema::unique($table, ['system_key']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.unit_conversions
                ADD CONSTRAINT unit_conversions_factor_check CHECK (factor > 0),
                ADD CONSTRAINT unit_conversions_units_check CHECK (from_unit_id <> to_unit_id)
            SQL);
        // One conversion in use between two units, in either direction.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX unit_conversions_tenant_id_pair_unique ON public.unit_conversions (
                tenant_id, LEAST(from_unit_id, to_unit_id), GREATEST(from_unit_id, to_unit_id)
            ) WHERE archived_at IS NULL
            SQL);

        TenantSchema::create('tax_rates', function (Blueprint $table): void {
            $table->string('name', 60);
            $table->string('kind', 12);
            $table->string('system_key', 40)->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            TenantSchema::unique($table, ['system_key']);
        });
        DB::statement("ALTER TABLE public.tax_rates ADD CONSTRAINT tax_rates_kind_check CHECK (kind IN ('taxable', 'exempt', 'nil_rated', 'non_gst'))");
        DB::statement('CREATE UNIQUE INDEX tax_rates_tenant_id_name_unique ON public.tax_rates (tenant_id, lower(name)) WHERE archived_at IS NULL');

        TenantSchema::create('tax_rate_versions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'tax_rate_id', 'tax_rates');
            $table->date('effective_from');
            $table->decimal('rate', 7, 4);
            // Compensation cess ended on 1 Feb 2026: kept for older documents only.
            $table->decimal('cess_rate', 7, 4)->default(0);
            $table->uuid('created_by')->nullable();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
            // Also the resolver's index: tax_rate_id =, effective_from <=.
            TenantSchema::unique($table, ['tax_rate_id', 'effective_from']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.tax_rate_versions
                ADD CONSTRAINT tax_rate_versions_rate_check CHECK (rate >= 0 AND rate <= 100),
                ADD CONSTRAINT tax_rate_versions_cess_rate_check CHECK (cess_rate >= 0),
                ADD CONSTRAINT tax_rate_versions_effective_from_check CHECK (effective_from >= DATE '2017-07-01')
            SQL);

        // Invoker's rights: it reads nothing, and refuses the owner too.
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.reject_tax_rate_version_change() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                today date := (pg_catalog.now() AT TIME ZONE 'Asia/Kolkata')::date;
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                    OR NEW.tax_rate_id IS DISTINCT FROM OLD.tax_rate_id THEN
                    RAISE EXCEPTION 'tax rate version % belongs to its rate', OLD.id
                        USING ERRCODE = 'insufficient_privilege';
                END IF;

                IF OLD.effective_from <= today OR NEW.effective_from <= today THEN
                    RAISE EXCEPTION 'tax rate version % is in effect and can''t be changed', OLD.id
                        USING ERRCODE = 'insufficient_privilege';
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.reject_tax_rate_version_change() FROM PUBLIC');
        DB::statement('CREATE TRIGGER tax_rate_versions_frozen BEFORE UPDATE ON public.tax_rate_versions FOR EACH ROW EXECUTE PROCEDURE public.reject_tax_rate_version_change()');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.units, public.unit_conversions, public.tax_rates, public.tax_rate_versions FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Masters are kept; not reversed (expand/contract).');
    }
};
