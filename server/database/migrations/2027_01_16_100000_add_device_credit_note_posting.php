<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Posting counter credit notes and exchanges (ADR 0044 amendment, S7b-2).
 *
 * - device_bills gains invoice_id, the bill a credit note returns (a web
 *   bill or a device's), so its notes are found when the bill posts; and
 *   exchange_bill_id, the new bill an exchange's note settles, received
 *   in the same entry and posted with it.
 * - device_bill_holds gains three reasons: the note's bill is held
 *   (bill_held) or was rejected (bill_rejected), or the note returns more
 *   than is left of the bill (return_exceeds_sale).
 * - A device's credit note posts as printed, so its round-off may be wider
 *   than a rounding step when an Admin accepts figures that don't add up:
 *   allowed for device notes only, as for device bills.
 * - device_bill_figures holds a note's figures too: invoice_id becomes
 *   nullable and credit_note_id is added, exactly one of them set.
 *
 * Expand-only: nullable columns without defaults, and checks the previous
 * release's rows and writes still pass. device_bills and
 * device_bill_figures stay insert-only.
 */
return new class extends Migration
{
    private const OLD_REASONS = "'figures_inconsistent', 'unknown_item', 'no_open_year', 'customer_refused', 'old_format'";

    private const NEW_REASONS = "'figures_inconsistent', 'unknown_item', 'no_open_year', 'customer_refused', 'old_format', 'bill_held', 'bill_rejected', 'return_exceeds_sale'";

    public function up(): void
    {
        Schema::table('device_bills', function (Blueprint $table): void {
            $table->uuid('invoice_id')->nullable();
            $table->uuid('exchange_bill_id')->nullable();

            $table->index(['tenant_id', 'invoice_id']);
            $table->index(['tenant_id', 'exchange_bill_id']);
        });

        Schema::table('device_bill_figures', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'credit_note_id', 'sales_credit_notes')->nullable();

            TenantSchema::unique($table, ['credit_note_id']);
        });

        DB::statement('ALTER TABLE public.device_bill_figures ALTER COLUMN invoice_id DROP NOT NULL');

        DB::statement(<<<'SQL'
            ALTER TABLE public.device_bill_figures
                ADD CONSTRAINT device_bill_figures_document_check CHECK ((invoice_id IS NULL) <> (credit_note_id IS NULL))
            SQL);

        DB::statement('ALTER TABLE public.device_bill_holds DROP CONSTRAINT device_bill_holds_reason_check, ADD CONSTRAINT device_bill_holds_reason_check CHECK (reason IN ('.self::NEW_REASONS.'))');

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_notes
                DROP CONSTRAINT sales_credit_notes_amounts_check,
                ADD CONSTRAINT sales_credit_notes_amounts_check CHECK (
                    gross_paise >= 0 AND discount_paise BETWEEN 0 AND gross_paise
                    AND taxable_paise >= 0 AND exempt_paise >= 0 AND nil_rated_paise >= 0 AND non_gst_paise >= 0
                    AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND (round_off_paise BETWEEN -100 AND 100 OR device_id IS NOT NULL) AND total_paise >= 0 AND cost_paise >= 0
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_notes
                DROP CONSTRAINT sales_credit_notes_amounts_check,
                ADD CONSTRAINT sales_credit_notes_amounts_check CHECK (
                    gross_paise >= 0 AND discount_paise BETWEEN 0 AND gross_paise
                    AND taxable_paise >= 0 AND exempt_paise >= 0 AND nil_rated_paise >= 0 AND non_gst_paise >= 0
                    AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND round_off_paise BETWEEN -100 AND 100 AND total_paise >= 0 AND cost_paise >= 0
                )
            SQL);
        DB::statement('ALTER TABLE public.device_bill_holds DROP CONSTRAINT device_bill_holds_reason_check, ADD CONSTRAINT device_bill_holds_reason_check CHECK (reason IN ('.self::OLD_REASONS.'))');
        DB::statement('ALTER TABLE public.device_bill_figures DROP CONSTRAINT device_bill_figures_document_check');
        DB::statement('ALTER TABLE public.device_bill_figures DROP COLUMN credit_note_id');
        DB::statement('ALTER TABLE public.device_bill_figures ALTER COLUMN invoice_id SET NOT NULL');
        DB::statement('ALTER TABLE public.device_bills DROP COLUMN exchange_bill_id, DROP COLUMN invoice_id');
    }
};
