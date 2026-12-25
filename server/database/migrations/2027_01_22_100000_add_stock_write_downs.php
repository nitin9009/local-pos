<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Stock written down to net realisable value, and written back (ADR 0032
 * amendment of 25 Dec 2026, #121; provisional until the CA confirms).
 *
 * - stock_write_downs: one run per row, a write-down or (PR 2) a write-back,
 *   with its typed reason, the selling cost offered, the voucher dated on
 *   the chosen day and, for a backdated run, the voucher dated the day it
 *   was posted that corrects the cost of goods sold already posted for the
 *   units that have left since.
 * - stock_write_down_lines: each variant's quantity held on the day and
 *   held when posted, its value on the day, the selling price without GST,
 *   the selling cost and NRV per unit, the amount, and the share corrected.
 *   A write-back's line names the write-down line it writes back.
 *
 * Both are insert-only (TableGuards NEVER_UPDATE and NEVER_DELETE; SELECT
 * and INSERT for the runtime user), like the vouchers they explain.
 *
 * Stock moves worth something but moving no quantity: a write-down lowers
 * the value of stock held and a write-back raises it, so the weighted
 * average follows. The checks admit quantity 0 only with a value, and the
 * move trigger only on a voucher of kind stock_write_down or
 * stock_write_back.
 *
 * Expand only: new tables, wider checks, and a move trigger that refuses
 * only what the previous release never writes.
 */
return new class extends Migration
{
    private const KINDS = "'opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment', 'sale', 'sale_return', 'shift_difference', 'cash_payment', 'cash_receipt'";

    private const NUMBER_TYPES = "'sales_invoice', 'bill_of_supply', 'credit_note', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'adjustment_voucher', 'cash_diff_voucher', 'cash_pay_voucher', 'cash_rcpt_voucher'";

    public function up(): void
    {
        TenantSchema::create('stock_write_downs', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            $table->string('kind', 10);
            // The day the stock is valued on, and the voucher's date.
            $table->date('as_on');
            $table->string('reason', 500);
            // The selling cost offered for every line: an amount per unit or a share of the price.
            $table->bigInteger('selling_cost_paise')->nullable();
            $table->decimal('selling_cost_percent', 5, 2)->nullable();
            $table->uuid('voucher_id');
            // Dated the day it was posted: the cost of goods sold already posted, corrected.
            $table->uuid('correction_voucher_id')->nullable();
            $table->uuid('created_by');
            $table->timestampsTz();

            TenantSchema::unique($table, ['voucher_id']);
            // The runs list: a branch's, newest first.
            $table->index(['tenant_id', 'branch_id', 'id']);
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.stock_write_downs
                ADD CONSTRAINT stock_write_downs_kind_check CHECK (kind IN ('write_down', 'write_back')),
                ADD CONSTRAINT stock_write_downs_reason_check CHECK (length(btrim(reason)) > 0),
                ADD CONSTRAINT stock_write_downs_selling_cost_check CHECK (
                    (selling_cost_paise IS NULL OR selling_cost_percent IS NULL)
                    AND coalesce(selling_cost_paise, 0) >= 0
                    AND coalesce(selling_cost_percent, 0) >= 0 AND coalesce(selling_cost_percent, 0) < 100
                ),
                ADD CONSTRAINT stock_write_downs_voucher_foreign FOREIGN KEY (tenant_id, voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT stock_write_downs_correction_voucher_foreign FOREIGN KEY (tenant_id, correction_voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT
            SQL);

        TenantSchema::create('stock_write_down_lines', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'write_down_id', 'stock_write_downs');
            $table->integer('line_no');
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants');
            // In the base unit: held on the day, and held when the run was posted.
            $table->decimal('held_on_date', 15, 3);
            $table->decimal('held_now', 15, 3);
            $table->bigInteger('value_on_date_paise');
            // Per base unit, in paise: the price without GST, the selling cost, and NRV offered and used.
            $table->bigInteger('selling_price_paise')->nullable();
            $table->bigInteger('selling_cost_paise')->nullable();
            $table->bigInteger('offered_nrv_paise')->nullable();
            $table->bigInteger('nrv_paise');
            // Written down (or back) on the day, and the share corrected through cost of goods sold.
            $table->bigInteger('amount_paise');
            $table->bigInteger('corrected_paise');
            $table->uuid('writes_back_line_id')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['write_down_id', 'line_no']);
            // A variant's write-downs, for the write-back.
            $table->index(['tenant_id', 'variant_id']);
            $table->index(['tenant_id', 'writes_back_line_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.stock_write_down_lines
                ADD CONSTRAINT stock_write_down_lines_line_no_check CHECK (line_no BETWEEN 1 AND 500),
                ADD CONSTRAINT stock_write_down_lines_figures_check CHECK (
                    held_on_date > 0 AND value_on_date_paise > 0 AND nrv_paise >= 0
                    AND coalesce(selling_price_paise, 0) >= 0 AND coalesce(selling_cost_paise, 0) >= 0
                    AND amount_paise > 0 AND corrected_paise >= 0 AND corrected_paise <= amount_paise
                ),
                ADD CONSTRAINT stock_write_down_lines_writes_back_foreign FOREIGN KEY (tenant_id, writes_back_line_id)
                    REFERENCES public.stock_write_down_lines (tenant_id, id) ON DELETE RESTRICT
            SQL);

        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement('ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('.self::KINDS.", 'stock_write_down', 'stock_write_back'))");

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.", 'writedown_voucher', 'writeback_voucher'))");
        }

        // A move worth something that moves no quantity: a value written down or back.
        DB::statement(<<<'SQL'
            ALTER TABLE public.stock_moves
                DROP CONSTRAINT stock_moves_quantity_check,
                DROP CONSTRAINT stock_moves_value_check,
                ADD CONSTRAINT stock_moves_quantity_check CHECK (quantity <> 0 OR value_paise <> 0),
                ADD CONSTRAINT stock_moves_value_check CHECK (
                    (quantity > 0 AND value_paise >= 0) OR (quantity < 0 AND value_paise <= 0) OR (quantity = 0 AND value_paise <> 0)
                )
            SQL);
        $this->moveTrigger(true);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.stock_write_downs, public.stock_write_down_lines FROM {$runtime}");
        }
    }

    public function down(): void
    {
        $this->moveTrigger(false);
        DB::statement(<<<'SQL'
            ALTER TABLE public.stock_moves
                DROP CONSTRAINT stock_moves_quantity_check,
                DROP CONSTRAINT stock_moves_value_check,
                ADD CONSTRAINT stock_moves_quantity_check CHECK (quantity <> 0),
                ADD CONSTRAINT stock_moves_value_check CHECK (
                    (quantity > 0 AND value_paise >= 0) OR (quantity < 0 AND value_paise <= 0)
                )
            SQL);

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }

        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement('ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('.self::KINDS.'))');
        DB::statement('DROP TABLE public.stock_write_down_lines');
        DB::statement('DROP TABLE public.stock_write_downs');
    }

    /**
     * A move's godown is in its company and its variant is goods; with
     * $valueOnly, a move of no quantity belongs to a write-down or
     * write-back voucher, written before its moves.
     */
    private function moveTrigger(bool $valueOnly): void
    {
        $check = $valueOnly ? <<<'SQL'

                IF NEW.quantity = 0 THEN
                    SELECT v.kind INTO voucher_kind
                    FROM public.vouchers v
                    WHERE v.tenant_id = NEW.tenant_id AND v.id = NEW.voucher_id;

                    IF voucher_kind IS NULL OR voucher_kind NOT IN ('stock_write_down', 'stock_write_back') THEN
                        RAISE EXCEPTION 'a stock move of no quantity belongs only to a write-down or write-back voucher, not %', coalesce(voucher_kind, 'none')
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
            SQL : '';

        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION public.check_stock_move() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS \$\$
            DECLARE
                godown_company uuid;
                item_kind text;
                voucher_kind text;
            BEGIN
                SELECT b.company_id INTO godown_company
                FROM public.godowns g
                JOIN public.branches b ON b.tenant_id = g.tenant_id AND b.id = g.branch_id
                WHERE g.tenant_id = NEW.tenant_id AND g.id = NEW.godown_id;

                IF godown_company IS DISTINCT FROM NEW.company_id THEN
                    RAISE EXCEPTION 'godown % is not in company %', NEW.godown_id, NEW.company_id
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT i.kind INTO item_kind
                FROM public.item_variants v
                JOIN public.items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
                WHERE v.tenant_id = NEW.tenant_id AND v.id = NEW.variant_id;

                IF item_kind IS DISTINCT FROM 'goods' THEN
                    RAISE EXCEPTION 'variant % is not of goods, so it has no stock', NEW.variant_id
                        USING ERRCODE = 'check_violation';
                END IF;
            {$check}
                RETURN NEW;
            END
            \$\$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_stock_move() FROM PUBLIC');
    }
};
