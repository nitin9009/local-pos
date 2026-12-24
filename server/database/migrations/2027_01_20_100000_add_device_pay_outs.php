<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Pay-outs and pay-ins from the counter app (ADR 0044 amendment, S7b-3b).
 *
 * - shift_cash_moves: a counter app's pay-out may be stored before it
 *   posts. A petty expense to an account the company doesn't allow is
 *   held (voucher_id null, and account_id null when the account isn't the
 *   company's) until an Admin decides it; its voucher is the decision's.
 * - shift_cash_move_holds: insert-only, one per held pay-out, with the
 *   account the counter recorded (no foreign key: it may not exist).
 * - shift_cash_move_decisions: insert-only, one per hold: posted as
 *   recorded (flagged), to another allowed account, to Cash short or over,
 *   each with an Admin's reason; or settled by the counter's correction.
 * - voucher_flags: without_right (the cashier lacked the right), and
 *   cash_loan_limit and cash_repayment_limit (a director's loan of
 *   ₹20,000 or more taken or repaid in cash, s.269SS and s.269T),
 *   director_loan_debit (a director's cash out that left the Directors'
 *   loan account in debit, by how much), and account_not_chosen (posted as recorded to an account
 *   not allowed for petty expenses), each with an amount.
 *
 * Expand only: wider checks and new tables. The previous release writes
 * only what the old checks allowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.shift_cash_moves DROP CONSTRAINT shift_cash_moves_reason_check');
        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_moves ADD CONSTRAINT shift_cash_moves_reason_check CHECK (
                (reason = 'safe_drop' AND direction = 'out' AND corrects_id IS NULL AND account_id IS NULL AND voucher_id IS NULL)
                OR (reason = 'safe_change' AND direction = 'in' AND corrects_id IS NULL AND account_id IS NULL AND voucher_id IS NULL)
                OR (reason = 'owner_drawings' AND direction = 'out' AND corrects_id IS NULL AND account_id IS NULL)
                OR (reason = 'owner_capital' AND direction = 'in' AND corrects_id IS NULL AND account_id IS NULL)
                OR (reason = 'petty_expense' AND direction = 'out' AND corrects_id IS NULL AND (account_id IS NOT NULL OR voucher_id IS NULL))
                OR (reason = 'correction' AND direction IN ('in', 'out') AND corrects_id IS NOT NULL AND account_id IS NULL)
            )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.voucher_flags
                DROP CONSTRAINT voucher_flags_flag_check,
                ADD CONSTRAINT voucher_flags_flag_check CHECK (flag IN ('sold_without_cost', 'cost_corrected', 'over_credit_limit', 'gst_not_reduced', 'itc_reversal_pending', 'figures_differ', 'cash_receipt_limit', 'without_right', 'cash_loan_limit', 'cash_repayment_limit', 'director_loan_debit', 'account_not_chosen')),
                DROP CONSTRAINT voucher_flags_where_check,
                ADD CONSTRAINT voucher_flags_where_check CHECK (
                    (flag IN ('over_credit_limit', 'figures_differ', 'cash_receipt_limit', 'without_right', 'cash_loan_limit', 'cash_repayment_limit', 'director_loan_debit', 'account_not_chosen') AND variant_id IS NULL AND branch_id IS NULL AND amount_paise > 0)
                    OR (flag = 'sold_without_cost' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise IS NULL)
                    OR (flag = 'cost_corrected' AND variant_id IS NOT NULL AND branch_id IS NOT NULL AND amount_paise <> 0)
                    OR (flag IN ('gst_not_reduced', 'itc_reversal_pending') AND variant_id IS NULL AND branch_id IS NULL AND amount_paise IS NULL)
                )
            SQL);

        TenantSchema::create('shift_cash_move_holds', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'move_id', 'shift_cash_moves');
            // App\Models\ShiftCashMoveHold::REASONS: never renamed.
            $table->string('reason', 30);
            // What the counter recorded, which may not be the company's account.
            $table->uuid('recorded_account_id')->nullable();
            $table->string('detail', 500);
            $table->timestampsTz();

            TenantSchema::unique($table, ['move_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_move_holds
                ADD CONSTRAINT shift_cash_move_holds_reason_check CHECK (reason IN ('account_not_chosen', 'unknown_account', 'account_archived', 'no_open_year'))
            SQL);

        TenantSchema::create('shift_cash_move_decisions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'hold_id', 'shift_cash_move_holds');
            // as_recorded, other_account, short_over: an Admin's; corrected: the counter's.
            $table->string('decision', 20);
            TenantSchema::foreignUuid($table, 'account_id', 'accounts')->nullable();
            TenantSchema::foreignUuid($table, 'voucher_id', 'vouchers')->nullable();
            $table->string('reason', 500)->nullable();
            $table->uuid('decided_by')->nullable();
            $table->timestampTz('decided_at');
            $table->timestampsTz();

            TenantSchema::unique($table, ['hold_id']);
            $table->foreign('decided_by')->references('id')->on('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_move_decisions
                ADD CONSTRAINT shift_cash_move_decisions_decision_check CHECK (
                    (decision IN ('as_recorded', 'other_account', 'short_over') AND account_id IS NOT NULL AND voucher_id IS NOT NULL AND reason IS NOT NULL AND decided_by IS NOT NULL)
                    OR (decision = 'corrected' AND account_id IS NULL AND voucher_id IS NULL AND decided_by IS NULL)
                )
            SQL);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.shift_cash_move_holds, public.shift_cash_move_decisions FROM {$runtime}");
        }
    }

    public function down(): void
    {
        // Forward only (expand/contract).
    }
};
