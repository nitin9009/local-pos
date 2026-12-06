<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TableGuards;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings (ADR 0025), and a short code per counter for invoice series.
 *
 * - setting_values (tenant): one override per key and scope (tenant,
 *   company, branch, counter). Resetting to inherited deletes the row; the
 *   audit chain keeps what it was.
 * - platform_settings (platform): the Super Admin's platform defaults.
 *   Changed, never deleted.
 * - counters.code: up to 4 letters or digits, unique per branch among
 *   counters in use. Existing counters get C1, C2, … per company: one
 *   statement across businesses with FORCE off and on again inside this
 *   migration's transaction, as in the directory backfill (ADR 0019).
 *   Nullable for now: the previous release doesn't set it (expand/contract).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('setting_values', function (Blueprint $table): void {
            $table->string('key', 100);
            $table->string('scope_type', 10);
            $table->uuid('scope_id')->nullable();
            $table->jsonb('value');
            $table->uuid('updated_by')->nullable();
            $table->foreign('updated_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.setting_values
                ADD CONSTRAINT setting_values_scope_type_check CHECK (scope_type IN ('tenant', 'company', 'branch', 'counter')),
                ADD CONSTRAINT setting_values_scope_id_check CHECK ((scope_type = 'tenant') = (scope_id IS NULL))
            SQL);
        // PostgreSQL 10 has no NULLS NOT DISTINCT, so the optional scope is coalesced.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX setting_values_scope_unique ON public.setting_values (
                tenant_id, key, scope_type, coalesce(scope_id, '00000000-0000-0000-0000-000000000000'::uuid)
            )
            SQL);

        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->string('key', 100)->primary();
            $table->jsonb('value');
            $table->uuid('updated_by')->nullable();
            $table->foreign('updated_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        TableGuards::protect('platform_settings');

        DB::statement('ALTER TABLE public.counters ADD COLUMN code varchar(4) NULL');
        DB::statement("ALTER TABLE public.counters ADD CONSTRAINT counters_code_format_check CHECK (code IS NULL OR code ~ '^[A-Z0-9]{1,4}$')");
        DB::statement('CREATE UNIQUE INDEX counters_tenant_id_branch_id_code_unique ON public.counters (tenant_id, branch_id, code) WHERE archived_at IS NULL AND code IS NOT NULL');

        DB::statement('ALTER TABLE public.counters NO FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE public.branches NO FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            UPDATE public.counters c
            SET code = 'C' || n.position
            FROM (
                -- Numbered across the company, like CounterService: the default
                -- format has no {BR}, so two branches must not share a code.
                SELECT k.id, row_number() OVER (PARTITION BY k.tenant_id, b.company_id ORDER BY k.created_at, k.id) AS position
                FROM public.counters k
                JOIN public.branches b ON b.tenant_id = k.tenant_id AND b.id = k.branch_id
                WHERE k.code IS NULL
            ) n
            WHERE c.id = n.id AND n.position < 1000
            SQL);
        DB::statement('ALTER TABLE public.branches FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE public.counters FORCE ROW LEVEL SECURITY');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.platform_settings FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Settings are kept; not reversed (expand/contract).');
    }
};
