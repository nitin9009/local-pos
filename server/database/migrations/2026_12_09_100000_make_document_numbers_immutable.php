<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issued document numbers never change (ADR 0025 amendment, CGST Rule 46).
 *
 * - The runtime user loses UPDATE on document_numbers: it only issues
 *   (INSERT) and reads. Nothing links a number to its document yet; when
 *   the billing PR needs that, it grants UPDATE on that one column.
 * - A table-owner trigger refuses any change to what was issued, for
 *   everyone, so it holds while cPanel's re-grant of ALL is in place
 *   (ADR 0021) and against the owner too. Invoker's rights, with its own
 *   search_path, like the other guards.
 *
 * Expand-safe: the previous release never updates document_numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.reject_document_number_change() RETURNS trigger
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
                THEN
                    RAISE EXCEPTION 'issued document numbers never change: % on %.% is not allowed', TG_OP, TG_TABLE_SCHEMA, TG_TABLE_NAME
                        USING ERRCODE = 'insufficient_privilege';
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.reject_document_number_change() FROM PUBLIC');

        // EXECUTE PROCEDURE, not EXECUTE FUNCTION: PostgreSQL 10 (CLAUDE.md).
        DB::statement('CREATE TRIGGER document_numbers_immutable BEFORE UPDATE ON public.document_numbers FOR EACH ROW EXECUTE PROCEDURE public.reject_document_number_change()');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE ON public.document_numbers FROM {$runtime}");
        }
    }

    public function down(): void
    {
        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("GRANT UPDATE ON public.document_numbers TO {$runtime}");
        }

        DB::statement('DROP TRIGGER IF EXISTS document_numbers_immutable ON public.document_numbers');
        DB::statement('DROP FUNCTION IF EXISTS public.reject_document_number_change()');
    }
};
