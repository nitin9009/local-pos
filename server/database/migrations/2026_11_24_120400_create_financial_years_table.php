<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial years of a company (architecture §7, ACC-07, ADR 0014).
 *
 * - The year runs from 1 April to 31 March: Income Tax, GST and the Companies
 *   Act s.2(41). The database accepts exactly that span. With a fixed span,
 *   one row per (company, start date) also rules out overlapping years.
 * - books_begin_on is the first date books are kept for in this year, for a
 *   business that starts using the product (or starts trading) mid-year.
 *   It falls within the year and defaults to starts_on. Postings dated
 *   before it are rejected (FinancialYear::acceptsPostingsOn(), enforced by
 *   the Posting Service in PR-14).
 * - locked_at blocks posting into a closed year (PR-13).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('financial_years', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('books_begin_on');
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
                ),
                ADD CONSTRAINT financial_years_books_begin_on_check CHECK (
                    starts_on <= books_begin_on AND books_begin_on <= ends_on
                )
            SQL);

        // A column default can't refer to another column, so a trigger fills
        // books_begin_on from starts_on when the insert leaves it out. The
        // function is schema-qualified and pins its own search path (CLAUDE.md).
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.financial_years_default_books_begin_on() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog
            AS $$
            BEGIN
                IF NEW.books_begin_on IS NULL THEN
                    NEW.books_begin_on := NEW.starts_on;
                END IF;
                RETURN NEW;
            END
            $$
            SQL);

        // EXECUTE PROCEDURE, not EXECUTE FUNCTION: PostgreSQL 10 (CLAUDE.md).
        DB::statement(<<<'SQL'
            CREATE TRIGGER financial_years_default_books_begin_on
                BEFORE INSERT ON public.financial_years
                FOR EACH ROW EXECUTE PROCEDURE public.financial_years_default_books_begin_on()
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_years');
        DB::statement('DROP FUNCTION IF EXISTS public.financial_years_default_books_begin_on()');
    }
};
