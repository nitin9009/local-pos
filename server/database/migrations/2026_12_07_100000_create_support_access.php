<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Super Admin support access (ADR 0024).
 *
 * - support_sessions (tenant): a request to read a business, its owner's
 *   approval or denial, the access window and how it ended.
 * - support_elevations (tenant): write access within a session, approved
 *   separately, narrower and shorter.
 * Both are kept for the record: guard_delete, and no DELETE for the
 * runtime user.
 *
 * Also an index on audit_log (tenant_id, actor_type, actor_id, occurred_at)
 * for a session's trail: equality and a time range, usable under
 * row-level security (ADR 0014, V5).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('support_sessions', function (Blueprint $table): void {
            $table->uuid('requested_by');
            $table->foreign('requested_by')->references('id')->on('users')->restrictOnDelete();
            $table->string('reason', 500);
            $table->smallInteger('minutes');
            $table->string('status', 10);
            $table->timestampTz('requested_at');
            $table->timestampTz('request_expires_at');
            $table->uuid('approved_by')->nullable();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('access_until')->nullable();
            $table->uuid('denied_by')->nullable();
            $table->foreign('denied_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('denied_at')->nullable();
            $table->string('denial_reason', 500)->nullable();
            $table->timestampTz('last_entered_at')->nullable();
            $table->uuid('ended_by')->nullable();
            $table->foreign('ended_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('ended_at')->nullable();
            $table->string('end_reason', 500)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'requested_at']);
        });
        DB::statement("ALTER TABLE public.support_sessions ADD CONSTRAINT support_sessions_status_check CHECK (status IN ('requested', 'approved', 'denied', 'expired', 'ended'))");

        TenantSchema::create('support_elevations', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'support_session_id', 'support_sessions');
            $table->jsonb('permissions');
            $table->string('reason', 500);
            $table->smallInteger('minutes');
            $table->string('status', 10);
            $table->timestampTz('requested_at');
            $table->timestampTz('request_expires_at');
            $table->uuid('approved_by')->nullable();
            $table->foreign('approved_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('access_until')->nullable();
            $table->uuid('denied_by')->nullable();
            $table->foreign('denied_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('denied_at')->nullable();
            $table->string('denial_reason', 500)->nullable();
            $table->timestampTz('first_used_at')->nullable();
            $table->uuid('ended_by')->nullable();
            $table->foreign('ended_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('ended_at')->nullable();
            $table->string('end_reason', 500)->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE public.support_elevations ADD CONSTRAINT support_elevations_status_check CHECK (status IN ('requested', 'approved', 'denied', 'expired', 'ended'))");

        DB::statement('CREATE INDEX audit_log_tenant_id_actor_occurred_at_index ON public.audit_log (tenant_id, actor_type, actor_id, occurred_at)');
        // The Tenants list reads support status from the platform chain (ADR 0024).
        DB::statement('CREATE INDEX platform_audit_log_action_occurred_at_index ON public.platform_audit_log (action, occurred_at)');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.support_sessions, public.support_elevations FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Support access is kept for the record; not reversed.');
    }
};
