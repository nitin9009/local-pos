<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Device-issued invoice numbers (ADR 0037, S2).
 *
 * - counters.code: up to 5 letters or digits (was 4), so "GWL01/R2627/0001"
 *   fits in 16 characters.
 * - credit_note joins the numbered document types.
 * - document_series says who numbers it: the server (issue()) or the
 *   counter's device (record()), and which counter owns it. A series only
 *   moves forward: the document_series_fixed trigger refuses any change but
 *   a higher last number, for everyone.
 * - document_numbers keeps the series, running number, bill and device of a
 *   recorded number, and the number before a jump of more than 1,000.
 * - document_number_gaps: why numbers are missing ("lost with device X"),
 *   for GSTR-1 Table 13. Written with a counter handover.
 * - counter_handovers: the last numbers a replaced counter PC printed, as
 *   an Admin recorded them, per document type. The new device starts after.
 * - document_number_conflicts: the quarantine. A printed bill whose number
 *   was already recorded for another bill, or that a replaced device issued
 *   after its handover, is kept here for an Admin, never refused.
 *
 * The three new tables are insert-only: guard_update and guard_delete, and
 * no UPDATE or DELETE for the runtime user.
 *
 * Expand-safe: the previous release inserts series without a mode (the
 * default is server), raises last numbers only, and never reads the new
 * columns or tables.
 */
return new class extends Migration
{
    private const NUMBER_TYPES = "'sales_invoice', 'credit_note', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'adjustment_voucher'";

    private const OLD_NUMBER_TYPES = "'sales_invoice', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'adjustment_voucher'";

    private const TABLES = ['document_number_gaps', 'counter_handovers', 'document_number_conflicts'];

    public function up(): void
    {
        // Widening a varchar changes only the catalogue on PostgreSQL 10.
        DB::statement('ALTER TABLE public.counters ALTER COLUMN code TYPE varchar(5)');
        DB::statement('ALTER TABLE public.counters DROP CONSTRAINT counters_code_format_check');
        DB::statement("ALTER TABLE public.counters ADD CONSTRAINT counters_code_format_check CHECK (code IS NULL OR code ~ '^[A-Z0-9]{1,5}$')");

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }

        Schema::table('document_series', function (Blueprint $table): void {
            $table->string('mode', 6)->default('server');
            TenantSchema::foreignUuid($table, 'counter_id', 'counters')->nullable();
            $table->smallInteger('width')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.document_series
                ADD CONSTRAINT document_series_mode_check CHECK (mode IN ('server', 'device')),
                ADD CONSTRAINT document_series_device_check CHECK (mode <> 'device' OR (counter_id IS NOT NULL AND width IS NOT NULL)),
                ADD CONSTRAINT document_series_width_check CHECK (width IS NULL OR width BETWEEN 1 AND 10)
            SQL);

        Schema::table('document_numbers', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'series_id', 'document_series')->nullable();
            $table->bigInteger('seq')->nullable();
            $table->uuid('document_id')->nullable();
            TenantSchema::foreignUuid($table, 'device_id', 'devices')->nullable();
            $table->bigInteger('jumped_from_seq')->nullable();
        });

        DB::statement('ALTER TABLE public.document_numbers ADD CONSTRAINT document_numbers_seq_check CHECK (seq IS NULL OR seq >= 1)');
        DB::statement('CREATE UNIQUE INDEX document_numbers_tenant_id_series_id_seq_unique ON public.document_numbers (tenant_id, series_id, seq) WHERE series_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX document_numbers_tenant_id_company_id_doc_type_document_id_unique ON public.document_numbers (tenant_id, company_id, doc_type, document_id) WHERE document_id IS NOT NULL');

        TenantSchema::create('counter_handovers', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            $table->string('doc_type', 20);
            TenantSchema::foreignUuid($table, 'series_id', 'document_series');
            $table->string('entered_number', 16)->nullable();
            $table->bigInteger('cutoff');
            $table->uuid('created_by');
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();

            TenantSchema::unique($table, ['device_id', 'doc_type']);
        });

        TenantSchema::create('document_number_gaps', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'series_id', 'document_series');
            $table->bigInteger('from_seq');
            $table->bigInteger('to_seq');
            $table->string('reason', 20);
            TenantSchema::foreignUuid($table, 'device_id', 'devices')->nullable();
            TenantSchema::foreignUuid($table, 'handover_id', 'counter_handovers')->nullable();
            $table->uuid('created_by');
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['tenant_id', 'series_id']);
        });

        TenantSchema::create('document_number_conflicts', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            TenantSchema::foreignUuid($table, 'device_id', 'devices');
            $table->string('doc_type', 20);
            $table->smallInteger('financial_year');
            TenantSchema::foreignUuid($table, 'series_id', 'document_series');
            $table->bigInteger('seq');
            $table->string('number', 16);
            $table->uuid('document_id');
            $table->date('document_date');
            $table->string('reason', 20);
            TenantSchema::foreignUuid($table, 'existing_number_id', 'document_numbers')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['company_id', 'doc_type', 'document_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.counter_handovers
                ADD CONSTRAINT counter_handovers_doc_type_check CHECK (doc_type IN ('sales_invoice', 'credit_note')),
                ADD CONSTRAINT counter_handovers_cutoff_check CHECK (cutoff >= 0)
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE public.document_number_gaps
                ADD CONSTRAINT document_number_gaps_range_check CHECK (from_seq >= 1 AND to_seq >= from_seq),
                ADD CONSTRAINT document_number_gaps_reason_check CHECK (reason IN ('lost_with_device'))
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE public.document_number_conflicts
                ADD CONSTRAINT document_number_conflicts_doc_type_check CHECK (doc_type IN ('sales_invoice', 'credit_note')),
                ADD CONSTRAINT document_number_conflicts_reason_check CHECK (reason IN ('number_taken', 'after_handover')),
                ADD CONSTRAINT document_number_conflicts_seq_check CHECK (seq >= 1)
            SQL);

        // A series only moves forward: what it is, whose it is and how it is
        // numbered never change, and its last number never goes down.
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.reject_document_series_change() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                    OR NEW.company_id IS DISTINCT FROM OLD.company_id
                    OR NEW.doc_type IS DISTINCT FROM OLD.doc_type
                    OR NEW.financial_year IS DISTINCT FROM OLD.financial_year
                    OR NEW.prefix IS DISTINCT FROM OLD.prefix
                    OR NEW.mode IS DISTINCT FROM OLD.mode
                    OR NEW.counter_id IS DISTINCT FROM OLD.counter_id
                    OR NEW.width IS DISTINCT FROM OLD.width
                    OR NEW.last_number < OLD.last_number
                THEN
                    RAISE EXCEPTION 'a document series only moves forward: % on %.% is not allowed', TG_OP, TG_TABLE_SCHEMA, TG_TABLE_NAME
                        USING ERRCODE = 'insufficient_privilege';
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.reject_document_series_change() FROM PUBLIC');
        // EXECUTE PROCEDURE, not EXECUTE FUNCTION: PostgreSQL 10 (CLAUDE.md).
        DB::statement('CREATE TRIGGER document_series_fixed BEFORE UPDATE ON public.document_series FOR EACH ROW EXECUTE PROCEDURE public.reject_document_series_change()');

        // What was recorded never changes, the new columns included.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.reject_document_number_change() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            BEGIN
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.tenant_id IS DISTINCT FROM OLD.tenant_id
                    OR NEW.company_id IS DISTINCT FROM OLD.company_id
                    OR NEW.counter_id IS DISTINCT FROM OLD.counter_id
                    OR NEW.financial_year IS DISTINCT FROM OLD.financial_year
                    OR NEW.doc_type IS DISTINCT FROM OLD.doc_type
                    OR NEW.number IS DISTINCT FROM OLD.number
                    OR NEW.issued_at IS DISTINCT FROM OLD.issued_at
                    OR NEW.series_id IS DISTINCT FROM OLD.series_id
                    OR NEW.seq IS DISTINCT FROM OLD.seq
                    OR NEW.document_id IS DISTINCT FROM OLD.document_id
                    OR NEW.device_id IS DISTINCT FROM OLD.device_id
                    OR NEW.jumped_from_seq IS DISTINCT FROM OLD.jumped_from_seq
                THEN
                    RAISE EXCEPTION 'issued document numbers never change: % on %.% is not allowed', TG_OP, TG_TABLE_SCHEMA, TG_TABLE_NAME
                        USING ERRCODE = 'insufficient_privilege';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON public.'.implode(', public.', self::TABLES)." FROM {$runtime}");
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }

        DB::statement('DROP TRIGGER IF EXISTS document_series_fixed ON public.document_series');
        DB::statement('DROP FUNCTION IF EXISTS public.reject_document_series_change()');
        DB::statement('DROP INDEX IF EXISTS public.document_numbers_tenant_id_company_id_doc_type_document_id_unique');
        DB::statement('DROP INDEX IF EXISTS public.document_numbers_tenant_id_series_id_seq_unique');

        // Dropping a column drops this table's constraints on it too.
        DB::statement('ALTER TABLE public.document_numbers DROP COLUMN IF EXISTS series_id, DROP COLUMN IF EXISTS seq, DROP COLUMN IF EXISTS document_id, DROP COLUMN IF EXISTS device_id, DROP COLUMN IF EXISTS jumped_from_seq');
        DB::statement('ALTER TABLE public.document_series DROP COLUMN IF EXISTS mode, DROP COLUMN IF EXISTS counter_id, DROP COLUMN IF EXISTS width');

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::OLD_NUMBER_TYPES.'))');
        }
    }
};
