<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * The stock ledger (ADR 0032): quantities in and out of a godown, written
 * only by App\Accounting\PostingService with the voucher that values them.
 * The database makes sure that:
 *
 *  - every voucher's stock moves are worth what its lines move the Stock
 *    account by: a deferred constraint trigger checks at commit, with the
 *    invoker's rights like the voucher balance check, so a voucher whose
 *    rows it can't see (no tenant set) is refused, not passed;
 *  - a move's godown belongs to its voucher's company, and its variant to
 *    an item of goods, not a service;
 *  - a move carries its voucher's posting date (composite foreign key);
 *  - quantities are in the item's base unit, numeric(15,3), never zero;
 *    a move in has a value of 0 or more, a move out 0 or less;
 *  - nothing posted changes or goes: no UPDATE, DELETE or TRUNCATE for the
 *    runtime user, a table-owner trigger refusing UPDATE for everyone, and
 *    guard_delete (ADR 0021).
 *
 * There is no check on the quantity on hand: stock may go below zero
 * (ADR 0032 §3).
 *
 * Expand-only: a new table, and the vouchers kind check widened to admit
 * opening stock. The previous release reads none of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('stock_moves', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('voucher_id');
            $table->smallInteger('line_no');
            $table->date('posting_date');
            TenantSchema::foreignUuid($table, 'godown_id', 'godowns');
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants');
            $table->decimal('quantity', 15, 3);
            $table->bigInteger('value_paise');
            $table->timestampsTz();

            TenantSchema::unique($table, ['voucher_id', 'line_no']);
            // On hand and a variant's ledger, by posting date (14b).
            $table->index(['tenant_id', 'company_id', 'variant_id', 'posting_date', 'id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.stock_moves
                ADD CONSTRAINT stock_moves_quantity_check CHECK (quantity <> 0),
                ADD CONSTRAINT stock_moves_value_check CHECK (
                    (quantity > 0 AND value_paise >= 0) OR (quantity < 0 AND value_paise <= 0)
                ),
                ADD CONSTRAINT stock_moves_line_no_check CHECK (line_no BETWEEN 1 AND 1000),
                ADD CONSTRAINT stock_moves_voucher_foreign FOREIGN KEY (tenant_id, company_id, voucher_id, posting_date)
                    REFERENCES public.vouchers (tenant_id, company_id, id, posting_date) ON DELETE RESTRICT
            SQL);

        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement("ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal', 'opening_stock'))");

        $this->stockValueTriggers();
        $this->moveTrigger();

        // Posted means posted, as for vouchers (reject_voucher_change).
        DB::statement('CREATE TRIGGER stock_moves_immutable BEFORE UPDATE ON public.stock_moves FOR EACH ROW EXECUTE PROCEDURE public.reject_voucher_change()');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.stock_moves FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('The stock ledger is kept; not reversed (expand/contract).');
    }

    /**
     * Every voucher is checked at commit: a new one, or one a move was
     * added to. Its moves' value equals what its lines move the Stock
     * account by (debits less credits); a voucher that touches neither
     * passes. Invoker's rights, so row-level security applies: with no
     * tenant set the voucher isn't visible and is refused.
     */
    private function stockValueTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_voucher_stock() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                target uuid;
                ledger bigint;
                moves bigint;
            BEGIN
                IF TG_TABLE_NAME = 'vouchers' THEN
                    target := NEW.id;
                ELSE
                    target := NEW.voucher_id;
                END IF;

                PERFORM 1 FROM public.vouchers v WHERE v.tenant_id = NEW.tenant_id AND v.id = target;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'voucher % can''t be checked: its rows are not visible', target
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT coalesce(sum(l.debit_paise - l.credit_paise), 0) INTO ledger
                FROM public.voucher_lines l
                JOIN public.accounts a ON a.tenant_id = l.tenant_id AND a.company_id = l.company_id AND a.id = l.account_id
                WHERE l.tenant_id = NEW.tenant_id AND l.voucher_id = target AND a.system_key = 'stock';

                SELECT coalesce(sum(m.value_paise), 0) INTO moves
                FROM public.stock_moves m
                WHERE m.tenant_id = NEW.tenant_id AND m.voucher_id = target;

                IF ledger <> moves THEN
                    RAISE EXCEPTION 'voucher %: its stock moves are worth % paise, but it moves the Stock account by %',
                        target, moves, ledger
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_voucher_stock() FROM PUBLIC');

        foreach (['vouchers', 'stock_moves'] as $table) {
            DB::statement("CREATE CONSTRAINT TRIGGER {$table}_stock_value AFTER INSERT ON public.{$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_voucher_stock()");
        }
    }

    /** A move's godown is in its company, and its variant is goods. */
    private function moveTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_stock_move() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                godown_company uuid;
                item_kind text;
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

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_stock_move() FROM PUBLIC');
        DB::statement('CREATE TRIGGER stock_moves_valid BEFORE INSERT ON public.stock_moves FOR EACH ROW EXECUTE PROCEDURE public.check_stock_move()');
    }
};
