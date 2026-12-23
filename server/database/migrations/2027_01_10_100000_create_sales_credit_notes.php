<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Returns and credit notes (ADR 0041, S4).
 *
 *  - sales_credit_notes: one invoice credited, numbered in the returning
 *    counter's credit note series (CGST Rule 53). The buyer, the place of
 *    supply and the rounding are the invoice's, copied, never worked out
 *    again. gst_reduced is false for a financial credit note after the
 *    s.34(2) cutoff and for a note against a bill of supply: neither goes
 *    into GSTR-1's credit notes. awaits_recipient_reversal marks a GST
 *    note to a registered buyer (s.34(2) proviso, Finance Act 2025).
 *  - sales_credit_note_lines: what came back of each invoice line, with
 *    its share of the line's amounts, and the stock's cost.
 *  - sales_credit_note_refunds: how it was refunded, one row per mode; in
 *    an exchange, the part set against the new bill ("exchange").
 *  - sales_invoice_payments gain the mode "exchange", naming the credit
 *    note whose refund pays part of the new bill.
 *  - vouchers gain the kind "sale_return"; voucher_flags gain
 *    gst_not_reduced and itc_reversal_pending.
 *  - financial_years gain annual_return_filed_on: the s.34(2) cutoff is
 *    30 November after the year, or that date if earlier.
 *
 * Deferred checks, at commit, failing closed without a business: a note's
 * refunds add up to its total; no invoice line comes back beyond what was
 * sold, over all notes; and an exchange's two halves are equal.
 *
 * The three tables are insert-only, like the invoice's: no UPDATE, DELETE
 * or TRUNCATE for the runtime user, their own BEFORE UPDATE trigger, and
 * guard_delete. Expand-only: every check widens or is new, so whatever the
 * previous release writes still passes.
 */
return new class extends Migration
{
    private const TABLES = ['sales_credit_notes', 'sales_credit_note_lines', 'sales_credit_note_refunds'];

    public function up(): void
    {
        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement("ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment', 'sale', 'sale_return'))");

        DB::statement('ALTER TABLE public.financial_years ADD COLUMN annual_return_filed_on date NULL');

        $this->creditNotes();
        $this->lines();
        $this->refunds();

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoice_payments
                ADD COLUMN credit_note_id uuid NULL,
                ADD CONSTRAINT sales_invoice_payments_credit_note_foreign FOREIGN KEY (tenant_id, credit_note_id)
                    REFERENCES public.sales_credit_notes (tenant_id, id) ON DELETE RESTRICT,
                DROP CONSTRAINT sales_invoice_payments_mode_check,
                ADD CONSTRAINT sales_invoice_payments_mode_check CHECK (mode IN ('cash', 'upi', 'card', 'credit', 'exchange')),
                ADD CONSTRAINT sales_invoice_payments_exchange_check CHECK ((mode = 'exchange') = (credit_note_id IS NOT NULL))
            SQL);
        DB::statement('CREATE INDEX sales_invoice_payments_credit_note_index ON public.sales_invoice_payments (tenant_id, credit_note_id)');

        DB::statement(<<<'SQL'
            ALTER TABLE public.voucher_flags
                DROP CONSTRAINT voucher_flags_flag_check,
                ADD CONSTRAINT voucher_flags_flag_check CHECK (flag IN ('sold_without_cost', 'cost_corrected', 'over_credit_limit', 'gst_not_reduced', 'itc_reversal_pending')),
                DROP CONSTRAINT voucher_flags_where_check,
                ADD CONSTRAINT voucher_flags_where_check CHECK (
                    (flag = 'over_credit_limit' AND variant_id IS NULL AND branch_id IS NULL AND amount_paise > 0)
                    OR (flag = 'sold_without_cost' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise IS NULL)
                    OR (flag = 'cost_corrected' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise <> 0)
                    OR (flag IN ('gst_not_reduced', 'itc_reversal_pending') AND variant_id IS NULL AND branch_id IS NULL AND amount_paise IS NULL)
                )
            SQL);

        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE ON public.{$table} FOR EACH ROW EXECUTE PROCEDURE public.reject_voucher_change()");
        }

        $this->refundedTrigger();
        $this->returnedTrigger();
        $this->exchangeTrigger();

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            foreach (self::TABLES as $table) {
                DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.{$table} FROM {$runtime}");
            }
        }
    }

    private function creditNotes(): void
    {
        TenantSchema::create('sales_credit_notes', function (Blueprint $table): void {
            // The invoice's company: a return is credited where it was sold.
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            // The returning counter's branch, which may be another of the company's.
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            TenantSchema::foreignUuid($table, 'financial_year_id', 'financial_years');
            $table->string('number', 16);
            $table->date('document_date');
            $table->timestampTz('issued_at');
            TenantSchema::foreignUuid($table, 'invoice_id', 'sales_invoices');
            TenantSchema::foreignUuid($table, 'party_id', 'parties')->nullable();
            $table->string('buyer_name', 200)->nullable();
            $table->char('buyer_gstin', 15)->nullable();
            $table->text('buyer_address')->nullable();
            $table->char('buyer_state_code', 2)->nullable();
            $table->char('supplier_gstin', 15)->nullable();
            $table->char('supplier_state_code', 2);
            $table->char('place_of_supply', 2);
            $table->boolean('inter_state');
            $table->string('rounding', 4);
            $table->boolean('gst_reduced');
            $table->boolean('after_cutoff');
            $table->boolean('awaits_recipient_reversal');
            $table->bigInteger('gross_paise');
            $table->bigInteger('discount_paise');
            $table->bigInteger('taxable_paise');
            $table->bigInteger('exempt_paise');
            $table->bigInteger('nil_rated_paise');
            $table->bigInteger('non_gst_paise');
            $table->bigInteger('cgst_paise');
            $table->bigInteger('sgst_paise');
            $table->bigInteger('igst_paise');
            $table->bigInteger('cess_paise');
            $table->integer('round_off_paise');
            $table->bigInteger('total_paise');
            $table->bigInteger('cost_paise');
            $table->smallInteger('line_count');
            $table->uuid('created_by')->nullable();
            TenantSchema::foreignUuid($table, 'device_id', 'devices')->nullable();
            $table->timestampsTz();

            // Rule 53: unique in the financial year, across the company.
            TenantSchema::unique($table, ['company_id', 'financial_year_id', 'number']);
            // An invoice's credit notes.
            $table->index(['tenant_id', 'invoice_id']);
            // A branch's credit notes, newest first.
            $table->index(['tenant_id', 'branch_id', 'document_date', 'id']);
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('supplier_state_code')->references('code')->on('gst_states')->restrictOnDelete();
            $table->foreign('place_of_supply')->references('code')->on('gst_states')->restrictOnDelete();
            $table->foreign('buyer_state_code')->references('code')->on('gst_states')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_notes
                ADD CONSTRAINT sales_credit_notes_rounding_check CHECK (rounding IN ('none', '0.50', '1.00')),
                ADD CONSTRAINT sales_credit_notes_amounts_check CHECK (
                    gross_paise >= 0 AND discount_paise BETWEEN 0 AND gross_paise
                    AND taxable_paise >= 0 AND exempt_paise >= 0 AND nil_rated_paise >= 0 AND non_gst_paise >= 0
                    AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND round_off_paise BETWEEN -100 AND 100 AND total_paise >= 0 AND cost_paise >= 0
                ),
                ADD CONSTRAINT sales_credit_notes_levy_check CHECK (
                    cgst_paise = sgst_paise AND (inter_state OR igst_paise = 0) AND (NOT inter_state OR cgst_paise = 0)
                ),
                ADD CONSTRAINT sales_credit_notes_total_check CHECK (
                    total_paise = taxable_paise + exempt_paise + nil_rated_paise + non_gst_paise
                        + cgst_paise + sgst_paise + igst_paise + cess_paise + round_off_paise
                ),
                ADD CONSTRAINT sales_credit_notes_gst_check CHECK (
                    (gst_reduced OR (cgst_paise = 0 AND sgst_paise = 0 AND igst_paise = 0 AND cess_paise = 0))
                    AND (NOT (gst_reduced AND after_cutoff))
                    AND (awaits_recipient_reversal = (gst_reduced AND buyer_gstin IS NOT NULL))
                ),
                ADD CONSTRAINT sales_credit_notes_buyer_check CHECK (buyer_gstin IS NULL OR party_id IS NOT NULL),
                ADD CONSTRAINT sales_credit_notes_line_count_check CHECK (line_count BETWEEN 1 AND 1000),
                ADD CONSTRAINT sales_credit_notes_issuer_check CHECK (created_by IS NOT NULL OR device_id IS NOT NULL)
            SQL);
    }

    private function lines(): void
    {
        TenantSchema::create('sales_credit_note_lines', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'credit_note_id', 'sales_credit_notes');
            $table->smallInteger('line_no');
            TenantSchema::foreignUuid($table, 'invoice_line_id', 'sales_invoice_lines');
            TenantSchema::foreignUuid($table, 'item_id', 'items');
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants');
            $table->string('item_name', 300);
            $table->string('hsn_code', 8)->nullable();
            TenantSchema::foreignUuid($table, 'unit_id', 'units');
            $table->string('uqc_code', 3);
            $table->decimal('quantity', 15, 3);
            $table->decimal('factor', 15, 3);
            // What comes back in the base unit, shared by running total like the
            // amounts, so all returns of a line move back what its sale moved out.
            $table->decimal('base_quantity', 15, 3);
            $table->bigInteger('unit_price_paise');
            $table->string('tax_kind', 10);
            $table->decimal('tax_rate', 7, 4);
            $table->decimal('cess_rate', 7, 4);
            $table->bigInteger('gross_paise');
            $table->bigInteger('line_discount_paise');
            $table->bigInteger('bill_discount_paise');
            $table->bigInteger('taxable_paise');
            $table->bigInteger('cgst_paise');
            $table->bigInteger('sgst_paise');
            $table->bigInteger('igst_paise');
            $table->bigInteger('cess_paise');
            $table->bigInteger('total_paise');
            // What the stock comes back at: the sale's own cost (ADR 0041 §5).
            $table->bigInteger('cost_paise');
            $table->timestampsTz();

            TenantSchema::unique($table, ['credit_note_id', 'line_no']);
            // What has come back of an invoice line, over all its notes.
            $table->index(['tenant_id', 'invoice_line_id']);
            $table->foreign('uqc_code')->references('code')->on('uqc_codes')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_note_lines
                ADD CONSTRAINT sales_credit_note_lines_line_no_check CHECK (line_no BETWEEN 1 AND 1000),
                ADD CONSTRAINT sales_credit_note_lines_quantity_check CHECK (quantity > 0 AND factor > 0 AND base_quantity >= 0),
                ADD CONSTRAINT sales_credit_note_lines_tax_kind_check CHECK (
                    tax_kind IN ('taxable', 'exempt', 'nil_rated', 'non_gst')
                    AND (tax_kind = 'taxable' OR (cgst_paise = 0 AND sgst_paise = 0 AND igst_paise = 0 AND cess_paise = 0))
                ),
                ADD CONSTRAINT sales_credit_note_lines_amounts_check CHECK (
                    unit_price_paise >= 0 AND gross_paise >= 0 AND line_discount_paise >= 0 AND bill_discount_paise >= 0
                    AND line_discount_paise + bill_discount_paise <= gross_paise
                    AND taxable_paise >= 0 AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND cgst_paise = sgst_paise AND (cgst_paise = 0 OR igst_paise = 0)
                    AND total_paise = taxable_paise + cgst_paise + sgst_paise + igst_paise + cess_paise
                    AND cost_paise >= 0
                )
            SQL);
    }

    private function refunds(): void
    {
        TenantSchema::create('sales_credit_note_refunds', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'credit_note_id', 'sales_credit_notes');
            $table->smallInteger('line_no');
            $table->string('mode', 10);
            $table->bigInteger('amount_paise');
            TenantSchema::foreignUuid($table, 'party_id', 'parties')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['credit_note_id', 'line_no']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_note_refunds
                ADD CONSTRAINT sales_credit_note_refunds_mode_check CHECK (mode IN ('cash', 'upi', 'card', 'credit', 'exchange')),
                ADD CONSTRAINT sales_credit_note_refunds_amount_check CHECK (amount_paise > 0),
                ADD CONSTRAINT sales_credit_note_refunds_party_check CHECK ((mode = 'credit') = (party_id IS NOT NULL)),
                ADD CONSTRAINT sales_credit_note_refunds_line_no_check CHECK (line_no BETWEEN 1 AND 20)
            SQL);
    }

    /**
     * A credit note's refunds add up to its total exactly, and a credit
     * refund names the note's own party. Invoker's rights: with no
     * business set the note can't be seen, and the check refuses.
     */
    private function refundedTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_credit_note_refunded() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                target uuid;
                total bigint;
                party uuid;
                refunded bigint;
                strangers integer;
            BEGIN
                IF TG_TABLE_NAME = 'sales_credit_notes' THEN
                    target := NEW.id;
                ELSE
                    target := NEW.credit_note_id;
                END IF;

                SELECT n.total_paise, n.party_id INTO total, party
                FROM public.sales_credit_notes n
                WHERE n.tenant_id = NEW.tenant_id AND n.id = target;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'credit note % can''t be checked: its rows are not visible', target
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT coalesce(sum(r.amount_paise), 0),
                       count(*) FILTER (WHERE r.mode = 'credit' AND r.party_id IS DISTINCT FROM party)
                INTO refunded, strangers
                FROM public.sales_credit_note_refunds r
                WHERE r.tenant_id = NEW.tenant_id AND r.credit_note_id = target;

                IF refunded <> total THEN
                    RAISE EXCEPTION 'credit note %: its refunds come to % paise, but its total is %', target, refunded, total
                        USING ERRCODE = 'check_violation';
                END IF;

                IF strangers > 0 THEN
                    RAISE EXCEPTION 'credit note %: a credit refund names another party than the note', target
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_credit_note_refunded() FROM PUBLIC');

        foreach (['sales_credit_notes', 'sales_credit_note_refunds'] as $table) {
            DB::statement("CREATE CONSTRAINT TRIGGER {$table}_refunded AFTER INSERT ON public.{$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_credit_note_refunded()");
        }
    }

    /**
     * A credit note line credits a line of the note's own invoice, and no
     * invoice line comes back beyond what was sold, over all its notes.
     */
    private function returnedTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_credit_note_returned() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                sold numeric;
                returned numeric;
            BEGIN
                SELECT l.quantity INTO sold
                FROM public.sales_invoice_lines l
                JOIN public.sales_credit_notes n ON n.tenant_id = l.tenant_id AND n.invoice_id = l.invoice_id
                WHERE l.tenant_id = NEW.tenant_id AND l.id = NEW.invoice_line_id AND n.id = NEW.credit_note_id;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'credit note %: line % is not a visible line of its invoice', NEW.credit_note_id, NEW.invoice_line_id
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT coalesce(sum(c.quantity), 0) INTO returned
                FROM public.sales_credit_note_lines c
                WHERE c.tenant_id = NEW.tenant_id AND c.invoice_line_id = NEW.invoice_line_id;

                IF returned > sold THEN
                    RAISE EXCEPTION 'invoice line %: % returned, but % was sold', NEW.invoice_line_id, returned, sold
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_credit_note_returned() FROM PUBLIC');
        DB::statement('CREATE CONSTRAINT TRIGGER sales_credit_note_lines_returned AFTER INSERT ON public.sales_credit_note_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_credit_note_returned()');
    }

    /**
     * An exchange's two halves are equal: what a credit note sets against
     * a new bill ("exchange" refunds) is what one new bill takes from it
     * ("exchange" payments naming the note).
     */
    private function exchangeTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_exchange_settled() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                target uuid;
                credited bigint;
                taken bigint;
                bills integer;
            BEGIN
                IF NEW.mode <> 'exchange' THEN
                    RETURN NULL;
                END IF;

                -- Both tables name the credit note.
                target := NEW.credit_note_id;

                PERFORM 1 FROM public.sales_credit_notes n WHERE n.tenant_id = NEW.tenant_id AND n.id = target;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'exchange of credit note % can''t be checked: its rows are not visible', target
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT coalesce(sum(r.amount_paise), 0) INTO credited
                FROM public.sales_credit_note_refunds r
                WHERE r.tenant_id = NEW.tenant_id AND r.credit_note_id = target AND r.mode = 'exchange';

                SELECT coalesce(sum(p.amount_paise), 0), count(DISTINCT p.invoice_id) INTO taken, bills
                FROM public.sales_invoice_payments p
                WHERE p.tenant_id = NEW.tenant_id AND p.credit_note_id = target;

                IF credited <> taken OR bills <> 1 THEN
                    RAISE EXCEPTION 'credit note %: % paise set against new bills, but % taken by % bill(s)', target, credited, taken, bills
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_exchange_settled() FROM PUBLIC');

        foreach (['sales_credit_note_refunds', 'sales_invoice_payments'] as $table) {
            DB::statement("CREATE CONSTRAINT TRIGGER {$table}_exchange AFTER INSERT ON public.{$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_exchange_settled()");
        }
    }

    public function down(): void
    {
        throw new LogicException('Credit notes are kept with the books; not reversed (expand/contract).');
    }
};
