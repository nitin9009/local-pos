<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Stock adjustments (ADR 0032 amendment of 19 Dec 2026): stock written off
 * with a reason (damage, expiry, shortage, theft, a gift or free sample,
 * other), or found, each posted through App\Accounting\PostingService as a
 * voucher of kind stock_adjustment with its stock moves, numbered in its
 * own series (SA/26-27/00001).
 *
 * stock_adjustments holds the reason of each, one row per voucher, written
 * in the same transaction. Like the books it is never changed or deleted:
 * no UPDATE, DELETE or TRUNCATE for the runtime user, and a table-owner
 * trigger refusing UPDATE for everyone. A mistake is reversed, with its
 * voucher.
 *
 * Expand-only: a new table, and the voucher kind and document type checks
 * widened. The previous release writes neither and reads past them.
 */
return new class extends Migration
{
    private const NUMBER_TYPES = "'sales_invoice', 'journal_voucher', 'opening_voucher', 'reversal_voucher', 'stock_adjustment_voucher'";

    public function up(): void
    {
        TenantSchema::create('stock_adjustments', function (Blueprint $table): void {
            $table->uuid('company_id');
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            $table->uuid('voucher_id');
            $table->string('reason', 20);
            $table->string('note', 500)->nullable();
            // CGST Act s.17(5)(h): credit on goods lost, stolen, destroyed,
            // written off, or given away may need reversing. Recorded with
            // the reason; the amount comes with the GST module.
            $table->boolean('itc_may_need_reversal');
            $table->uuid('created_by');
            $table->timestampsTz();

            TenantSchema::unique($table, ['voucher_id']);
            // The adjustments list: a branch's, newest first.
            $table->index(['tenant_id', 'branch_id', 'id']);
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.stock_adjustments
                ADD CONSTRAINT stock_adjustments_reason_check CHECK (
                    reason IN ('damage', 'expiry', 'shortage', 'theft', 'gift_sample', 'other', 'found')
                ),
                ADD CONSTRAINT stock_adjustments_note_check CHECK (reason <> 'other' OR coalesce(length(note), 0) > 0),
                ADD CONSTRAINT stock_adjustments_voucher_foreign FOREIGN KEY (tenant_id, voucher_id)
                    REFERENCES public.vouchers (tenant_id, id) ON DELETE RESTRICT
            SQL);

        // Posted means posted, as for vouchers and their stock moves.
        DB::statement('CREATE TRIGGER stock_adjustments_immutable BEFORE UPDATE ON public.stock_adjustments FOR EACH ROW EXECUTE PROCEDURE public.reject_voucher_change()');

        DB::statement('ALTER TABLE public.vouchers DROP CONSTRAINT vouchers_kind_check');
        DB::statement("ALTER TABLE public.vouchers ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal', 'opening_stock', 'stock_adjustment'))");

        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.stock_adjustments FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Stock adjustments are kept; not reversed (expand/contract).');
    }
};
