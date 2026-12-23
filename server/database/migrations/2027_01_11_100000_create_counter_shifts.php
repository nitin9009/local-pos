<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Shifts at a counter (ADR 0042, S5-1).
 *
 *  - counter_shifts: one per opening, made with the UUID the browser (or,
 *    from S7b, the device) made, with the float, the business date (India,
 *    at opening) and where it came from. One open at a counter at a time:
 *    open means no row in shift_closes.
 *  - shift_handovers: the shift passed to another cashier, with an
 *    optional count, recorded and never posted.
 *  - shift_cash_moves: cash to or from the safe (S5-1); a mistake is
 *    corrected by an opposite move naming it. Notes on the shift: one Cash
 *    account, so nothing here is posted (ADR 0042 §4, option A).
 *  - shift_counts: what was counted, with the expected figures as they
 *    were then, so a later document never changes a recorded difference.
 *  - shift_closes: one per shift, naming its count; the difference is
 *    posted at once within the tolerance, else at approval.
 *  - shift_approvals: one per closed shift, naming the count approved, and
 *    whether the person who closed it approved it (only when nobody else
 *    may).
 *  - cleared_bills: a bill with lines cleared at a web counter, unsaved:
 *    counted on the shift's report, without its lines or customer.
 *  - sales_invoices and sales_credit_notes gain shift_id, on the same
 *    counter as the document; existing documents stay outside shifts.
 *  - vouchers gain the kind shift_difference, numbered CD/26-27/00001.
 *
 * Every table is insert-only: SELECT and INSERT for the runtime user, with
 * guard_update and guard_delete. A deferred trigger refuses a second open
 * shift at a counter, failing closed without a business. Expand-only:
 * new tables, nullable columns and widened checks.
 */
return new class extends Migration
{
    private const TABLES = ['counter_shifts', 'shift_handovers', 'shift_cash_moves', 'shift_counts', 'shift_closes', 'shift_approvals', 'cleared_bills'];

    private const NUMBER_TYPES = "'sales_invoice', 'bill_of_supply', 'credit_note', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'adjustment_voucher', 'cash_difference_voucher'";

    public function up(): void
    {
        $this->shifts();
        $this->handovers();
        $this->cashMoves();
        $this->counts();
        $this->closes();
        $this->approvals();
        $this->clearedBills();
        $this->documents();
        $this->oneOpenTrigger();

        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement("ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment', 'sale', 'sale_return', 'shift_difference'))");

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            foreach (self::TABLES as $table) {
                DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.{$table} FROM {$runtime}");
            }
        }
    }

    private function shifts(): void
    {
        TenantSchema::create('counter_shifts', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            // The India calendar date at opening: a shift past midnight keeps it.
            $table->date('business_date');
            $table->uuid('opened_by');
            // When it opened: the device's own time for a device's shift.
            $table->timestampTz('opened_at');
            // When the server received it.
            $table->timestampTz('received_at');
            $table->bigInteger('float_paise');
            $table->string('source', 10);
            TenantSchema::foreignUuid($table, 'device_id', 'devices')->nullable();
            $table->timestampsTz();

            // A document's shift is on the document's own counter.
            TenantSchema::unique($table, ['id', 'counter_id']);
            // A counter's shifts, newest first.
            $table->index(['tenant_id', 'counter_id', 'opened_at']);
            // A branch's shifts by business date (S5-2's Shifts page).
            $table->index(['tenant_id', 'branch_id', 'business_date']);
            $table->foreign('opened_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.counter_shifts
                ADD CONSTRAINT counter_shifts_float_check CHECK (float_paise BETWEEN 0 AND 100000000000),
                ADD CONSTRAINT counter_shifts_source_check CHECK (source IN ('web', 'device') AND (source = 'device') = (device_id IS NOT NULL))
            SQL);
    }

    private function handovers(): void
    {
        TenantSchema::create('shift_handovers', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'shift_id', 'counter_shifts');
            $table->uuid('from_user');
            $table->uuid('to_user');
            $table->timestampTz('handed_at');
            // An optional count at the handover, with what was expected then.
            $table->bigInteger('counted_cash_paise')->nullable();
            $table->bigInteger('expected_cash_paise')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'shift_id', 'handed_at']);
            $table->foreign('from_user')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('to_user')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_handovers
                ADD CONSTRAINT shift_handovers_users_check CHECK (from_user <> to_user),
                ADD CONSTRAINT shift_handovers_count_check CHECK (
                    (counted_cash_paise IS NULL) = (expected_cash_paise IS NULL)
                    AND (counted_cash_paise IS NULL OR counted_cash_paise BETWEEN 0 AND 100000000000)
                )
            SQL);
    }

    private function cashMoves(): void
    {
        TenantSchema::create('shift_cash_moves', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'shift_id', 'counter_shifts');
            // in: into the drawer; out: out of it.
            $table->string('direction', 3);
            // App\Shifts\ShiftCashReasons: never renamed.
            $table->string('reason', 30);
            $table->bigInteger('amount_paise');
            $table->string('note', 200)->nullable();
            $table->uuid('corrects_id')->nullable();
            $table->uuid('created_by');
            $table->timestampTz('moved_at');
            $table->timestampsTz();

            TenantSchema::unique($table, ['id', 'shift_id']);
            // A move is corrected once.
            TenantSchema::unique($table, ['corrects_id']);
            $table->index(['tenant_id', 'shift_id']);
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_moves
                ADD CONSTRAINT shift_cash_moves_corrects_foreign FOREIGN KEY (tenant_id, corrects_id, shift_id)
                    REFERENCES public.shift_cash_moves (tenant_id, id, shift_id) ON DELETE RESTRICT,
                ADD CONSTRAINT shift_cash_moves_amount_check CHECK (amount_paise BETWEEN 1 AND 100000000000),
                ADD CONSTRAINT shift_cash_moves_reason_check CHECK (
                    (reason = 'safe_drop' AND direction = 'out' AND corrects_id IS NULL)
                    OR (reason = 'safe_change' AND direction = 'in' AND corrects_id IS NULL)
                    OR (reason = 'correction' AND direction IN ('in', 'out') AND corrects_id IS NOT NULL)
                )
            SQL);
    }

    private function counts(): void
    {
        TenantSchema::create('shift_counts', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'shift_id', 'counter_shifts');
            $table->uuid('counted_by');
            $table->timestampTz('counted_at');
            // Whether the expected figures were hidden until it was saved.
            $table->boolean('blind');
            $table->bigInteger('cash_paise');
            // Notes by count ("500" => 4), and coins as one amount in paise.
            $table->jsonb('denominations')->nullable();
            // What the card machine and the UPI app said, if typed: recorded, not posted.
            $table->bigInteger('upi_paise')->nullable();
            $table->bigInteger('card_paise')->nullable();
            // What was expected when it was counted.
            $table->bigInteger('expected_cash_paise');
            $table->bigInteger('expected_upi_paise');
            $table->bigInteger('expected_card_paise');
            // Credit, shown but never counted.
            $table->bigInteger('credit_paise');
            $table->bigInteger('difference_paise');
            $table->timestampsTz();

            TenantSchema::unique($table, ['id', 'shift_id']);
            $table->index(['tenant_id', 'shift_id']);
            $table->foreign('counted_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_counts
                ADD CONSTRAINT shift_counts_amounts_check CHECK (
                    cash_paise BETWEEN 0 AND 100000000000
                    AND (upi_paise IS NULL OR upi_paise BETWEEN 0 AND 100000000000)
                    AND (card_paise IS NULL OR card_paise BETWEEN 0 AND 100000000000)
                ),
                ADD CONSTRAINT shift_counts_difference_check CHECK (difference_paise = cash_paise - expected_cash_paise),
                ADD CONSTRAINT shift_counts_denominations_check CHECK (denominations IS NULL OR jsonb_typeof(denominations) = 'object')
            SQL);
    }

    private function closes(): void
    {
        TenantSchema::create('shift_closes', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'shift_id', 'counter_shifts');
            $table->uuid('count_id');
            $table->uuid('closed_by');
            $table->timestampTz('closed_at');
            // The India calendar date of the close: the difference's date.
            $table->date('closed_on');
            // The tolerance in force when it closed.
            $table->bigInteger('tolerance_paise');
            $table->boolean('needs_approval');
            // The difference posted at the close (within the tolerance).
            $table->uuid('voucher_id')->nullable();
            $table->timestampsTz();

            // A shift closes once; an approval names the close.
            TenantSchema::unique($table, ['shift_id']);
            $table->foreign('closed_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_closes
                ADD CONSTRAINT shift_closes_count_foreign FOREIGN KEY (tenant_id, count_id, shift_id)
                    REFERENCES public.shift_counts (tenant_id, id, shift_id) ON DELETE RESTRICT,
                ADD CONSTRAINT shift_closes_voucher_foreign FOREIGN KEY (tenant_id, voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT shift_closes_tolerance_check CHECK (tolerance_paise >= 0),
                ADD CONSTRAINT shift_closes_approval_check CHECK (NOT needs_approval OR voucher_id IS NULL)
            SQL);
    }

    private function approvals(): void
    {
        TenantSchema::create('shift_approvals', function (Blueprint $table): void {
            $table->uuid('shift_id');
            $table->uuid('count_id');
            $table->uuid('approved_by');
            $table->timestampTz('approved_at');
            // Approved by the person who closed it: nobody else may (ADR 0042 §6).
            $table->boolean('self_approved');
            $table->uuid('voucher_id')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['shift_id']);
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_approvals
                ADD CONSTRAINT shift_approvals_close_foreign FOREIGN KEY (tenant_id, shift_id)
                    REFERENCES public.shift_closes (tenant_id, shift_id) ON DELETE RESTRICT,
                ADD CONSTRAINT shift_approvals_count_foreign FOREIGN KEY (tenant_id, count_id, shift_id)
                    REFERENCES public.shift_counts (tenant_id, id, shift_id) ON DELETE RESTRICT,
                ADD CONSTRAINT shift_approvals_voucher_foreign FOREIGN KEY (tenant_id, voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT
            SQL);
    }

    private function clearedBills(): void
    {
        TenantSchema::create('cleared_bills', function (Blueprint $table): void {
            // id: the bill's own UUID, made when it started.
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            $table->uuid('shift_id')->nullable();
            $table->uuid('cleared_by');
            $table->timestampTz('cleared_at');
            $table->smallInteger('line_count');
            $table->bigInteger('total_paise');
            $table->timestampsTz();

            $table->index(['tenant_id', 'shift_id']);
            $table->foreign('cleared_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.cleared_bills
                ADD CONSTRAINT cleared_bills_shift_foreign FOREIGN KEY (tenant_id, shift_id, counter_id)
                    REFERENCES public.counter_shifts (tenant_id, id, counter_id) ON DELETE RESTRICT,
                ADD CONSTRAINT cleared_bills_amounts_check CHECK (line_count BETWEEN 1 AND 1000 AND total_paise BETWEEN 0 AND 100000000000)
            SQL);
    }

    /** A document's shift, on the document's own counter. */
    private function documents(): void
    {
        foreach (['sales_invoices', 'sales_credit_notes'] as $table) {
            DB::statement(<<<SQL
                ALTER TABLE public.{$table}
                    ADD COLUMN shift_id uuid NULL,
                    ADD CONSTRAINT {$table}_shift_foreign FOREIGN KEY (tenant_id, shift_id, counter_id)
                        REFERENCES public.counter_shifts (tenant_id, id, counter_id) ON DELETE RESTRICT
                SQL);
            DB::statement("CREATE INDEX {$table}_shift_index ON public.{$table} (tenant_id, shift_id)");
        }
    }

    /**
     * One open shift at a counter: open means not in shift_closes.
     * Invoker's rights: with no business set the new shift can't be seen,
     * and the check refuses. The service holds an advisory lock on the
     * counter as well, so two openings wait for each other.
     */
    private function oneOpenTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_one_open_shift() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                open_shifts integer;
            BEGIN
                PERFORM 1 FROM public.counter_shifts s WHERE s.tenant_id = NEW.tenant_id AND s.id = NEW.id;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'shift % can''t be checked: its rows are not visible', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT count(*) INTO open_shifts
                FROM public.counter_shifts s
                WHERE s.tenant_id = NEW.tenant_id AND s.counter_id = NEW.counter_id
                  AND NOT EXISTS (
                      SELECT 1 FROM public.shift_closes c WHERE c.tenant_id = s.tenant_id AND c.shift_id = s.id
                  );

                IF open_shifts > 1 THEN
                    RAISE EXCEPTION 'counter %: % shifts are open, but only one may be', NEW.counter_id, open_shifts
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_one_open_shift() FROM PUBLIC');
        DB::statement('CREATE CONSTRAINT TRIGGER counter_shifts_one_open AFTER INSERT ON public.counter_shifts DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_one_open_shift()');
    }

    public function down(): void
    {
        throw new LogicException('Shifts are kept with the books; not reversed (expand/contract).');
    }
};
