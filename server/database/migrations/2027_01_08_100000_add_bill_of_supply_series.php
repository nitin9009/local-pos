<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bills of supply get their own series per counter (ADR 0035 §11, CGST
 * Rule 49): bill_of_supply joins the counter-numbered document types, in
 * the series and numbers, a handover's last numbers, the quarantine and
 * the bills a device sends.
 *
 * Expand-only: each check only widens, so whatever the previous release
 * writes still passes, and it never writes the new type.
 */
return new class extends Migration
{
    private const NUMBER_TYPES = "'sales_invoice', 'bill_of_supply', 'credit_note', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'adjustment_voucher'";

    private const COUNTER_TYPES = "'sales_invoice', 'bill_of_supply', 'credit_note'";

    public function up(): void
    {
        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }

        foreach (['counter_handovers', 'document_number_conflicts', 'device_bills'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::COUNTER_TYPES.'))');
        }
    }

    public function down(): void
    {
        throw new LogicException('Numbers issued as bills of supply are kept; not reversed (expand/contract).');
    }
};
