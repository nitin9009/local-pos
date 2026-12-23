<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Posting counter bills (ADR 0044, S7b-1).
 *
 * - sales_invoices and sales_credit_notes gain cashier_id: who billed, the
 *   signed-in user at the web counter, the PIN session's cashier on a
 *   device. Lists and shift reports name them.
 * - A device's bill posts as printed, so its round-off can be wider than
 *   the bill's rounding step when an Admin accepts printed figures that
 *   don't add up: the round-off check allows that for device bills only.
 * - voucher_flags gains figures_differ (the server worked the bill out
 *   differently) and cash_receipt_limit (cash of ₹2,00,000 or more on one
 *   device bill, s.269ST), each with an amount.
 * - device_bills accepts bill_of_supply, which the push has always taken
 *   (S7a's check left it out).
 * - device_bill_holds: a stored bill the poster couldn't post, with its
 *   reason; device_bill_hold_decisions: an Admin's answer, one per hold.
 * - device_bill_figures: the server's figures for a bill whose printed
 *   figures differ, for the bill's page.
 *
 * The new tables are insert-only (guard_update and guard_delete, no
 * UPDATE or DELETE for the runtime user). Expand-only: nullable columns
 * without defaults, checks the previous release's rows and writes still
 * pass, and tables it never reads.
 */
return new class extends Migration
{
    private const TABLES = ['device_bill_holds', 'device_bill_hold_decisions', 'device_bill_figures'];

    private const DOCUMENTS = ['sales_invoices', 'sales_credit_notes'];

    private const HOLD_REASONS = "'figures_inconsistent', 'unknown_item', 'no_open_year', 'customer_refused', 'old_format'";

    public function up(): void
    {
        foreach (self::DOCUMENTS as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->uuid('cashier_id')->nullable();
                $table->foreign('cashier_id')->references('id')->on('users')->restrictOnDelete();
            });
        }

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoices
                DROP CONSTRAINT sales_invoices_amounts_check,
                ADD CONSTRAINT sales_invoices_amounts_check CHECK (
                    bill_discount_paise >= 0 AND gross_paise >= 0 AND discount_paise BETWEEN bill_discount_paise AND gross_paise
                    AND taxable_paise >= 0 AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND (round_off_paise BETWEEN -50 AND 50 OR device_id IS NOT NULL) AND total_paise >= 0
                )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.voucher_flags
                DROP CONSTRAINT voucher_flags_flag_check,
                ADD CONSTRAINT voucher_flags_flag_check CHECK (flag IN ('sold_without_cost', 'cost_corrected', 'over_credit_limit', 'gst_not_reduced', 'itc_reversal_pending', 'figures_differ', 'cash_receipt_limit')),
                DROP CONSTRAINT voucher_flags_where_check,
                ADD CONSTRAINT voucher_flags_where_check CHECK (
                    (flag IN ('over_credit_limit', 'figures_differ', 'cash_receipt_limit') AND variant_id IS NULL AND branch_id IS NULL AND amount_paise > 0)
                    OR (flag = 'sold_without_cost' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise IS NULL)
                    OR (flag = 'cost_corrected' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise <> 0)
                    OR (flag IN ('gst_not_reduced', 'itc_reversal_pending') AND variant_id IS NULL AND branch_id IS NULL AND amount_paise IS NULL)
                )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.device_bills
                DROP CONSTRAINT device_bills_doc_type_check,
                ADD CONSTRAINT device_bills_doc_type_check CHECK (doc_type IN ('sales_invoice', 'bill_of_supply', 'credit_note'))
            SQL);

        TenantSchema::create('device_bill_holds', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'device_bill_id', 'device_bills');
            $table->string('reason', 30);
            $table->string('detail', 500)->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['device_bill_id']);
        });

        TenantSchema::create('device_bill_hold_decisions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'hold_id', 'device_bill_holds');
            $table->string('decision', 8);
            $table->string('reason', 500)->nullable();
            $table->uuid('decided_by');
            $table->foreign('decided_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();

            TenantSchema::unique($table, ['hold_id']);
        });

        TenantSchema::create('device_bill_figures', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'invoice_id', 'sales_invoices');
            // What the bill printed, and what the server works out from its lines.
            $table->bigInteger('printed_total_paise');
            $table->bigInteger('server_total_paise')->nullable();
            $table->bigInteger('difference_paise');
            // recomputed: the server's own working; accepted: an Admin
            // accepted printed figures that didn't add up.
            $table->string('reason', 10);
            // The lines that differ: [{line_no, field, printed, server}].
            $table->jsonb('lines');
            $table->timestampsTz();

            TenantSchema::unique($table, ['invoice_id']);
        });

        DB::statement('ALTER TABLE public.device_bill_holds ADD CONSTRAINT device_bill_holds_reason_check CHECK (reason IN ('.self::HOLD_REASONS.'))');
        DB::statement(<<<'SQL'
            ALTER TABLE public.device_bill_hold_decisions
                ADD CONSTRAINT device_bill_hold_decisions_decision_check CHECK (
                    decision = 'accepted' OR (decision = 'rejected' AND reason IS NOT NULL)
                )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE public.device_bill_figures
                ADD CONSTRAINT device_bill_figures_reason_check CHECK (reason IN ('recomputed', 'accepted')),
                ADD CONSTRAINT device_bill_figures_difference_check CHECK (difference_paise > 0)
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

        foreach (self::DOCUMENTS as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP COLUMN IF EXISTS cashier_id");
        }
    }
};
