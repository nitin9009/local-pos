<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A voucher's stock moves are fixed when it is posted (ADR 0032 §1), the
 * way its lines are fixed by line_count. Before this, moves could be added
 * to an old voucher later as long as they were worth nothing in all (a +5
 * and a −5), and the stock value check passed.
 *
 *  - vouchers.stock_move_count: the moves the voucher carries, set by the
 *    Posting Service when it posts.
 *  - check_voucher_stock() also counts the moves; a voucher with a count
 *    and a different number of moves is refused at commit.
 *  - Existing vouchers are counted now, so they are protected too. That is
 *    a derived column on posted rows; no amount, date or number changes.
 *    vouchers_immutable is disabled only for that, inside this migration's
 *    transaction, one business at a time (FORCE binds the owner too).
 *
 * Expand-only: the column is nullable, and a null count isn't checked, so
 * the previous release (which doesn't set it) still posts during a deploy
 * or after a rollback. A later contract step can count those and make the
 * column NOT NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.vouchers ADD COLUMN stock_move_count smallint');
        DB::statement('ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_stock_move_count_check CHECK (stock_move_count BETWEEN 0 AND 1000)');

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.check_voucher_stock() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                target uuid;
                expected_moves integer;
                found_moves integer;
                ledger bigint;
                moves bigint;
            BEGIN
                IF TG_TABLE_NAME = 'vouchers' THEN
                    target := NEW.id;
                ELSE
                    target := NEW.voucher_id;
                END IF;

                SELECT v.stock_move_count INTO expected_moves
                FROM public.vouchers v
                WHERE v.tenant_id = NEW.tenant_id AND v.id = target;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'voucher % can''t be checked: its rows are not visible', target
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT coalesce(sum(l.debit_paise - l.credit_paise), 0) INTO ledger
                FROM public.voucher_lines l
                JOIN public.accounts a ON a.tenant_id = l.tenant_id AND a.company_id = l.company_id AND a.id = l.account_id
                WHERE l.tenant_id = NEW.tenant_id AND l.voucher_id = target AND a.system_key = 'stock';

                SELECT count(*), coalesce(sum(m.value_paise), 0) INTO found_moves, moves
                FROM public.stock_moves m
                WHERE m.tenant_id = NEW.tenant_id AND m.voucher_id = target;

                IF expected_moves IS NOT NULL AND found_moves <> expected_moves THEN
                    RAISE EXCEPTION 'voucher %: it has % stock moves, but was posted with %',
                        target, found_moves, expected_moves
                        USING ERRCODE = 'check_violation';
                END IF;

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

        DB::statement('ALTER TABLE public.vouchers DISABLE TRIGGER vouchers_immutable');

        $context = app(TenantContext::class);

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $context->run($tenant, function (): void {
                DB::statement(<<<'SQL'
                    UPDATE public.vouchers v
                    SET stock_move_count = (
                        SELECT count(*) FROM public.stock_moves m
                        WHERE m.tenant_id = v.tenant_id AND m.voucher_id = v.id
                    )
                    WHERE v.stock_move_count IS NULL
                    SQL);
            });
        }

        DB::statement('ALTER TABLE public.vouchers ENABLE TRIGGER vouchers_immutable');
    }

    public function down(): void
    {
        throw new LogicException('The stock move count is kept; not reversed (expand/contract).');
    }
};
