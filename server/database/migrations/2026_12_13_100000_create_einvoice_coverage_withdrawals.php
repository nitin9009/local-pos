<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Withdrawing provisional e-invoicing coverage (ADR 0026 amendment).
 *
 * - turnover_declarations.reason: why a correction replaced the earlier
 *   declaration for its year. Required for corrections by EInvoicing.
 * - einvoice_coverage.threshold_paise: the threshold the coverage was
 *   recorded under, so a later rise in the threshold never withdraws it.
 * - einvoice_coverage_withdrawals (tenant): a correction that leaves a
 *   recorded coverage unsupported withdraws it with a row here, never by
 *   changing or deleting the coverage row. At most one per coverage row.
 *
 * Expand-only: new nullable columns and a new table, which the previous
 * release ignores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('turnover_declarations', function (Blueprint $table): void {
            $table->string('reason', 500)->nullable();
        });

        Schema::table('einvoice_coverage', function (Blueprint $table): void {
            $table->bigInteger('threshold_paise')->nullable();
        });

        TenantSchema::create('einvoice_coverage_withdrawals', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'einvoice_coverage_id', 'einvoice_coverage');
            // The correction that left the coverage unsupported.
            TenantSchema::foreignUuid($table, 'turnover_declaration_id', 'turnover_declarations');
            $table->string('reason', 500);
            $table->uuid('withdrawn_by');
            $table->foreign('withdrawn_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampsTz();
            TenantSchema::unique($table, ['einvoice_coverage_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.einvoice_coverage_withdrawals
                ADD CONSTRAINT einvoice_coverage_withdrawals_reason_check CHECK (length(btrim(reason)) > 0)
            SQL);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.einvoice_coverage_withdrawals FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Withdrawals are kept; not reversed (expand/contract).');
    }
};
