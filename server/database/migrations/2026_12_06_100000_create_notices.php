<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * In-app notices (ADR 0023 amendment of 3 Dec 2026): a tenant table, so
 * row-level security keeps each business's notices to itself. Laravel's
 * own `notifications` table is keyed by user across tenants and would let
 * the runtime user read every business's notices.
 *
 * A notice names its kind and carries display data, never a secret.
 * Read notices older than 90 days are deleted by notices:prune.
 *
 * Also an index on audit_log (tenant_id, subject_id, occurred_at): the
 * lockout alert counts a cashier's recent locks with equality and a
 * timestamp range, which row-level security lets use an index (ADR 0014, V5).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('notices', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'membership_id', 'memberships');
            $table->string('kind', 50);
            $table->jsonb('data');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at');

            $table->index(['tenant_id', 'membership_id', 'created_at']);
        });

        DB::statement('CREATE INDEX audit_log_tenant_id_subject_id_occurred_at_index ON public.audit_log (tenant_id, subject_id, occurred_at)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS public.audit_log_tenant_id_subject_id_occurred_at_index');
        Schema::dropIfExists('notices');
    }
};
