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
 * The HSN/SAC library and e-invoicing coverage (ADR 0026 §5, §6).
 *
 * - hsn_codes (platform): the official HSN and SAC master, filled only by
 *   `php artisan hsn:import` as the owner role. Codes of 2, 4, 6 or 8
 *   digits, with their chapter, heading and subheading stored, so lookups
 *   by prefix are `=` on an index. A code that leaves the master is
 *   retired, never deleted. Suggested rates are suggestions only, with
 *   their source and a date on or after 22 Sep 2025, when today's slabs
 *   began. The runtime user may only read it.
 * - turnover_declarations (tenant): a PAN's aggregate turnover for a
 *   financial year, as declared by someone in the business. Never changed;
 *   a later declaration for the same PAN and year supersedes it.
 * - einvoice_coverage (tenant): the date from which a PAN must e-invoice,
 *   recorded when a declaration first shows it. Coverage stays: never
 *   changed or deleted. The earliest row for a PAN counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hsn_codes', function (Blueprint $table): void {
            $table->string('code', 8)->primary();
            $table->string('kind', 3);
            $table->text('description');
            $table->char('chapter', 2);
            $table->char('heading', 4)->nullable();
            $table->char('subheading', 6)->nullable();
            $table->decimal('suggested_rate', 7, 4)->nullable();
            $table->string('rate_source', 200)->nullable();
            $table->date('rate_effective_from')->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();
            $table->index('chapter');
            $table->index('heading');
            $table->index('subheading');
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.hsn_codes
                ADD CONSTRAINT hsn_codes_code_check CHECK (code ~ '^[0-9]{2}([0-9]{2}){0,3}$'),
                ADD CONSTRAINT hsn_codes_kind_check CHECK (kind IN ('hsn', 'sac')),
                ADD CONSTRAINT hsn_codes_prefixes_check CHECK (
                    chapter = substr(code, 1, 2)
                    AND heading IS NOT DISTINCT FROM (CASE WHEN length(code) >= 4 THEN substr(code, 1, 4) END)
                    AND subheading IS NOT DISTINCT FROM (CASE WHEN length(code) >= 6 THEN substr(code, 1, 6) END)
                ),
                ADD CONSTRAINT hsn_codes_rate_check CHECK (suggested_rate >= 0 AND suggested_rate <= 100),
                ADD CONSTRAINT hsn_codes_rate_complete_check CHECK (
                    (suggested_rate IS NULL) = (rate_source IS NULL)
                    AND (suggested_rate IS NULL) = (rate_effective_from IS NULL)
                ),
                ADD CONSTRAINT hsn_codes_rate_effective_from_check CHECK (rate_effective_from >= DATE '2025-09-22')
            SQL);
        TableGuards::protect('hsn_codes');

        TenantSchema::create('turnover_declarations', function (Blueprint $table): void {
            $table->char('pan', 10);
            // The year it starts: 2024 is 2024-25.
            $table->smallInteger('financial_year');
            $table->bigInteger('turnover_paise');
            $table->uuid('declared_by');
            $table->foreign('declared_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['tenant_id', 'pan', 'financial_year']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.turnover_declarations
                ADD CONSTRAINT turnover_declarations_pan_check CHECK (pan ~ '^[A-Z]{5}[0-9]{4}[A-Z]$'),
                ADD CONSTRAINT turnover_declarations_year_check CHECK (financial_year BETWEEN 2017 AND 2100),
                ADD CONSTRAINT turnover_declarations_turnover_check CHECK (turnover_paise >= 0)
            SQL);

        TenantSchema::create('einvoice_coverage', function (Blueprint $table): void {
            $table->char('pan', 10);
            $table->date('covered_from');
            TenantSchema::foreignUuid($table, 'turnover_declaration_id', 'turnover_declarations');
            $table->timestampsTz();
            $table->index(['tenant_id', 'pan']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.einvoice_coverage
                ADD CONSTRAINT einvoice_coverage_pan_check CHECK (pan ~ '^[A-Z]{5}[0-9]{4}[A-Z]$'),
                ADD CONSTRAINT einvoice_coverage_covered_from_check CHECK (covered_from >= DATE '2018-04-01' AND extract(month FROM covered_from) = 4 AND extract(day FROM covered_from) = 1)
            SQL);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON public.hsn_codes FROM {$runtime}");
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.turnover_declarations, public.einvoice_coverage FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Masters and declarations are kept; not reversed (expand/contract).');
    }
};
