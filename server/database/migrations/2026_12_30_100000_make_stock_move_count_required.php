<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Contract step for vouchers.stock_move_count (ADR 0032, amendment of
 * 19 Dec 2026). The expand step left the column nullable, so a release
 * that didn't set it could still post during a deploy or after a rollback.
 * Every release since sets it, so the previous release does too.
 *
 *  - Any voucher still without a count is counted from its stock moves,
 *    one business at a time (FORCE binds the owner too). That is a derived
 *    column on posted rows; no amount, date or number changes.
 *    vouchers_immutable is disabled only for that, inside this migration's
 *    transaction, and only if a business has such a voucher.
 *  - Then the column is NOT NULL. check_voucher_stock() keeps its
 *    "IS NOT NULL" test, which is now always true; it changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $context = app(TenantContext::class);
        $disabled = false;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $context->run($tenant, function () use (&$disabled): void {
                if (! DB::table('vouchers')->whereNull('stock_move_count')->exists()) {
                    return;
                }

                if (! $disabled) {
                    DB::statement('ALTER TABLE public.vouchers DISABLE TRIGGER vouchers_immutable');
                    $disabled = true;
                }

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

        if ($disabled) {
            DB::statement('ALTER TABLE public.vouchers ENABLE TRIGGER vouchers_immutable');
        }

        DB::statement('ALTER TABLE public.vouchers ALTER COLUMN stock_move_count SET NOT NULL');
    }

    public function down(): void
    {
        throw new LogicException('The stock move count stays required; not reversed (expand/contract).');
    }
};
