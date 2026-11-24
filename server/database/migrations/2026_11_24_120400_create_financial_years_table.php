<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial years of a company (architecture §7, ACC-07).
 *
 * An Indian financial year runs from 1 April to 31 March, for GST and for
 * the Companies Act, so the database only accepts exactly that span (ADR 0014).
 * With a fixed span, one row per (company, start date) also rules out
 * overlapping years. locked_at blocks posting into a closed year (PR-13).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('financial_years', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->timestampTz('locked_at')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['company_id', 'starts_on']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.financial_years
                ADD CONSTRAINT financial_years_april_to_march_check CHECK (
                    EXTRACT(MONTH FROM starts_on) = 4
                    AND EXTRACT(DAY FROM starts_on) = 1
                    AND ends_on = (starts_on + INTERVAL '1 year' - INTERVAL '1 day')::date
                )
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_years');
    }
};
