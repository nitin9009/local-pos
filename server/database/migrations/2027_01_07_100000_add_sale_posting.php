<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Posting a sale (ADR 0040, S3).
 *
 *  - vouchers gain the kind "sale". A sale voucher carries its invoice's
 *    number, so no new document type.
 *  - sales_invoice_payments: how each invoice was paid, one row per
 *    payment, written by InvoiceStore with the invoice. A deferred
 *    constraint trigger refuses, at commit, an invoice whose payments
 *    don't add up to its total exactly, or a credit row whose party isn't
 *    the invoice's.
 *  - voucher_flags: what a voucher leaves for review (sold without a cost,
 *    cost corrected, over the credit limit), written with it.
 *
 * Both tables are never changed or deleted: no UPDATE, DELETE or TRUNCATE
 * for the runtime user, their own BEFORE UPDATE trigger, and guard_delete.
 *
 * Expand-only: nothing writes sales_invoices yet (S3's callers are W2 and
 * S7b), so the payments check can't refuse what the previous release
 * writes. The previous release reads past the new kind and tables.
 */
return new class extends Migration
{
    private const TABLES = ['sales_invoice_payments', 'voucher_flags'];

    public function up(): void
    {
        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement("ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment', 'sale'))");

        TenantSchema::create('sales_invoice_payments', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'invoice_id', 'sales_invoices');
            $table->smallInteger('line_no');
            $table->string('mode', 10);
            $table->bigInteger('amount_paise');
            // Cash only: what was handed over. The change is never posted.
            $table->bigInteger('tendered_paise')->nullable();
            TenantSchema::foreignUuid($table, 'party_id', 'parties')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['invoice_id', 'line_no']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoice_payments
                ADD CONSTRAINT sales_invoice_payments_mode_check CHECK (mode IN ('cash', 'upi', 'card', 'credit')),
                ADD CONSTRAINT sales_invoice_payments_amount_check CHECK (amount_paise > 0),
                ADD CONSTRAINT sales_invoice_payments_tendered_check CHECK (
                    tendered_paise IS NULL OR (mode = 'cash' AND tendered_paise >= amount_paise)
                ),
                ADD CONSTRAINT sales_invoice_payments_party_check CHECK (mode <> 'credit' OR party_id IS NOT NULL),
                ADD CONSTRAINT sales_invoice_payments_line_no_check CHECK (line_no BETWEEN 1 AND 20)
            SQL);

        $this->paidTrigger();

        TenantSchema::create('voucher_flags', function (Blueprint $table): void {
            $table->uuid('voucher_id');
            $table->string('flag', 20);
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants')->nullable();
            TenantSchema::foreignUuid($table, 'branch_id', 'branches')->nullable();
            $table->bigInteger('amount_paise')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'voucher_id']);
            // A sale's missing cost, and its later correction, by variant and branch.
            $table->index(['tenant_id', 'variant_id', 'branch_id', 'flag']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.voucher_flags
                ADD CONSTRAINT voucher_flags_flag_check CHECK (flag IN ('sold_without_cost', 'cost_corrected', 'over_credit_limit')),
                ADD CONSTRAINT voucher_flags_where_check CHECK (
                    (flag = 'over_credit_limit' AND variant_id IS NULL AND branch_id IS NULL AND amount_paise > 0)
                    OR (flag = 'sold_without_cost' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise IS NULL)
                    OR (flag = 'cost_corrected' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise <> 0)
                ),
                ADD CONSTRAINT voucher_flags_voucher_foreign FOREIGN KEY (tenant_id, voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT
            SQL);

        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE ON public.{$table} FOR EACH ROW EXECUTE PROCEDURE public.reject_voucher_change()");
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            foreach (self::TABLES as $table) {
                DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.{$table} FROM {$runtime}");
            }
        }
    }

    /**
     * An invoice's payments add up to its total exactly, and a credit row
     * names the invoice's own party: checked at commit, after the invoice
     * and all its payments are in. Invoker's rights, so row-level security
     * applies: with no business set the invoice can't be seen, and the
     * check refuses (fails closed).
     */
    private function paidTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_invoice_paid() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                target uuid;
                total bigint;
                party uuid;
                paid bigint;
                strangers integer;
            BEGIN
                IF TG_TABLE_NAME = 'sales_invoices' THEN
                    target := NEW.id;
                ELSE
                    target := NEW.invoice_id;
                END IF;

                SELECT i.total_paise, i.party_id INTO total, party
                FROM public.sales_invoices i
                WHERE i.tenant_id = NEW.tenant_id AND i.id = target;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'invoice % can''t be checked: its rows are not visible', target
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT coalesce(sum(p.amount_paise), 0),
                       count(*) FILTER (WHERE p.mode = 'credit' AND p.party_id IS DISTINCT FROM party)
                INTO paid, strangers
                FROM public.sales_invoice_payments p
                WHERE p.tenant_id = NEW.tenant_id AND p.invoice_id = target;

                IF paid <> total THEN
                    RAISE EXCEPTION 'invoice %: its payments come to % paise, but its total is %', target, paid, total
                        USING ERRCODE = 'check_violation';
                END IF;

                IF strangers > 0 THEN
                    RAISE EXCEPTION 'invoice %: a credit payment names another party than the invoice', target
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_invoice_paid() FROM PUBLIC');

        foreach (['sales_invoices', 'sales_invoice_payments'] as $table) {
            DB::statement("CREATE CONSTRAINT TRIGGER {$table}_paid AFTER INSERT ON public.{$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_invoice_paid()");
        }
    }

    public function down(): void
    {
        throw new LogicException('Payments and flags are kept with the books; not reversed (expand/contract).');
    }
};
