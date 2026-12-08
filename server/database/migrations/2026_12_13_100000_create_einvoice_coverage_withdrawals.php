<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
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
 *   Existing rows get the threshold their `einvoice.covered` audit entry
 *   recorded (₹5 crore, the only one in force so far), per business inside
 *   TenantContext::run because FORCE binds the owner too. Then NOT NULL.
 *   Its default is the threshold in force now, only so the previous
 *   release, which doesn't set it, can still record coverage after a
 *   rollback; this release always sets it. A later release drops the
 *   default (contract).
 * - einvoice_coverage_withdrawals (tenant): a correction that leaves a
 *   recorded coverage unsupported withdraws it with a row here, never by
 *   changing or deleting the coverage row. At most one per coverage row.
 *
 * The previous release ignores the new table and reason column.
 */
return new class extends Migration
{
    /** ₹5 crore: the only platform threshold in force before this release. */
    private const FIRST_THRESHOLD_PAISE = 5_000_000_000;

    public function up(): void
    {
        Schema::table('turnover_declarations', function (Blueprint $table): void {
            $table->string('reason', 500)->nullable();
        });

        Schema::table('einvoice_coverage', function (Blueprint $table): void {
            $table->bigInteger('threshold_paise')->nullable();
        });
        $this->fillThresholds();
        $inForce = $this->thresholdInForce();
        DB::statement("ALTER TABLE public.einvoice_coverage ALTER COLUMN threshold_paise SET DEFAULT {$inForce}");
        DB::statement('ALTER TABLE public.einvoice_coverage ALTER COLUMN threshold_paise SET NOT NULL');
        DB::statement('ALTER TABLE public.einvoice_coverage ADD CONSTRAINT einvoice_coverage_threshold_check CHECK (threshold_paise > 0)');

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

    /**
     * Each existing coverage row gets the threshold recorded with it in the
     * audit log; a row without one (there should be none) gets ₹5 crore, the
     * only threshold in force before this release.
     */
    private function fillThresholds(): void
    {
        $context = app(TenantContext::class);

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $context->run($tenant, function (): void {
                foreach (DB::table('einvoice_coverage')->whereNull('threshold_paise')->orderBy('id')->pluck('id') as $id) {
                    $recorded = DB::table('audit_log')
                        ->where('action', 'einvoice.covered')
                        ->where('subject_type', 'einvoice_coverage')
                        ->where('subject_id', (string) $id)
                        ->value('new_values');
                    $values = is_string($recorded) ? json_decode($recorded, true) : null;
                    $threshold = is_array($values) && is_int($values['threshold_paise'] ?? null) && $values['threshold_paise'] > 0
                        ? $values['threshold_paise']
                        : self::FIRST_THRESHOLD_PAISE;

                    DB::table('einvoice_coverage')->where('id', (string) $id)->update(['threshold_paise' => $threshold]);
                }
            });
        }
    }

    /** The platform threshold now: the stored platform value, or the default. */
    private function thresholdInForce(): int
    {
        $stored = DB::table('platform_settings')->where('key', 'einvoice.threshold_paise')->value('value');
        $value = is_string($stored) ? json_decode($stored, true) : null;
        /** @var array<string, array{default: mixed}> $definitions */
        $definitions = config('settings.definitions');
        $threshold = is_int($value) ? $value : (int) $definitions['einvoice.threshold_paise']['default'];

        if ($threshold <= 0) {
            throw new LogicException('The e-invoicing threshold in force is not a positive amount.');
        }

        return $threshold;
    }

    public function down(): void
    {
        throw new LogicException('Withdrawals are kept; not reversed (expand/contract).');
    }
};
