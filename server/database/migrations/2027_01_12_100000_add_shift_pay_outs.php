<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pay-outs and pay-ins that post (ADR 0042 amendment, S5-2).
 *
 *  - shift_cash_moves gains the reasons owner_drawings (out), owner_capital
 *    (in) and petty_expense (out, naming its expense account), each with
 *    the voucher that posted it; a correction of one names the reversal.
 *    The safe's moves stay notes on the shift, never posted.
 *  - vouchers gain the kinds cash_payment and cash_receipt, numbered in the
 *    company's CP and CR series.
 *
 * Expand-only: nullable columns and widened checks, so the previous
 * release (which writes only the safe's moves) works with this schema.
 */
return new class extends Migration
{
    private const NUMBER_TYPES = "'sales_invoice', 'bill_of_supply', 'credit_note', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'adjustment_voucher', 'cash_diff_voucher', 'cash_pay_voucher', 'cash_rcpt_voucher'";

    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_moves
                ADD COLUMN account_id uuid NULL,
                ADD COLUMN voucher_id uuid NULL,
                ADD CONSTRAINT shift_cash_moves_account_foreign FOREIGN KEY (tenant_id, account_id)
                    REFERENCES public.accounts (tenant_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT shift_cash_moves_voucher_foreign FOREIGN KEY (tenant_id, voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT
            SQL);
        DB::statement('CREATE UNIQUE INDEX shift_cash_moves_voucher_unique ON public.shift_cash_moves (tenant_id, voucher_id)');

        DB::statement('ALTER TABLE public.shift_cash_moves DROP CONSTRAINT shift_cash_moves_reason_check');
        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_moves ADD CONSTRAINT shift_cash_moves_reason_check CHECK (
                (reason = 'safe_drop' AND direction = 'out' AND corrects_id IS NULL AND account_id IS NULL AND voucher_id IS NULL)
                OR (reason = 'safe_change' AND direction = 'in' AND corrects_id IS NULL AND account_id IS NULL AND voucher_id IS NULL)
                OR (reason = 'owner_drawings' AND direction = 'out' AND corrects_id IS NULL AND account_id IS NULL AND voucher_id IS NOT NULL)
                OR (reason = 'owner_capital' AND direction = 'in' AND corrects_id IS NULL AND account_id IS NULL AND voucher_id IS NOT NULL)
                OR (reason = 'petty_expense' AND direction = 'out' AND corrects_id IS NULL AND account_id IS NOT NULL AND voucher_id IS NOT NULL)
                OR (reason = 'correction' AND direction IN ('in', 'out') AND corrects_id IS NOT NULL AND account_id IS NULL)
            )
            SQL);

        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement("ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment', 'sale', 'sale_return', 'shift_difference', 'cash_payment', 'cash_receipt'))");

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }
    }

    public function down(): void
    {
        throw new LogicException('Pay-outs are kept with the books; not reversed (expand/contract).');
    }
};
