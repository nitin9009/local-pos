<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only audit logs with a hash chain (architecture §9, NFR-5, ADR 0015).
 *
 * - audit_log: one chain per tenant. A tenant table with forced row-level
 *   security, so a tenant only ever sees its own entries.
 * - platform_audit_log: one chain for platform actions that belong to no
 *   tenant (Super Admin creating or suspending tenants).
 *
 * Each entry stores the SHA-256 of its own content and of the previous
 * entry's hash, so any change, removal or reordering breaks the chain
 * (`php artisan audit:verify`). Two layers keep the rows unchanged:
 *  1. the runtime user may only SELECT and INSERT (ADR 0006);
 *  2. a trigger rejects UPDATE, DELETE and TRUNCATE for everyone, including
 *     the owner, unless the trigger itself is dropped, which only the owner
 *     can do and which the chain would reveal.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('audit_log', function (Blueprint $table): void {
            $this->entryColumns($table);

            TenantSchema::unique($table, ['seq']);
        });

        Schema::create('platform_audit_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $this->entryColumns($table);

            $table->unique(['seq']);
        });

        $this->checks('audit_log');
        $this->checks('platform_audit_log');

        DB::statement(<<<'SQL'
            CREATE FUNCTION public.reject_audit_change() RETURNS trigger
                LANGUAGE plpgsql
                SET search_path = pg_catalog
            AS $$
            BEGIN
                RAISE EXCEPTION 'audit entries are append-only: % on % is not allowed', TG_OP, TG_TABLE_NAME
                    USING ERRCODE = 'insufficient_privilege';
            END
            $$
            SQL);

        foreach (['audit_log', 'platform_audit_log'] as $table) {
            // EXECUTE PROCEDURE, not EXECUTE FUNCTION: PostgreSQL 10 (CLAUDE.md).
            DB::statement("CREATE TRIGGER {$table}_no_update_or_delete BEFORE UPDATE OR DELETE ON public.{$table} FOR EACH ROW EXECUTE PROCEDURE public.reject_audit_change()");
            DB::statement("CREATE TRIGGER {$table}_no_truncate BEFORE TRUNCATE ON public.{$table} FOR EACH STATEMENT EXECUTE PROCEDURE public.reject_audit_change()");
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.audit_log, public.platform_audit_log FROM {$runtime}");
        }
    }

    public function down(): void
    {
        // migrate:rollback is blocked (CLAUDE.md). An audit log is never dropped.
        throw new LogicException('Audit logs are never dropped.');
    }

    private function entryColumns(Blueprint $table): void
    {
        // Position in the chain: 1, 2, 3, ... with no gaps.
        $table->bigInteger('seq');
        $table->timestampTz('occurred_at', 6);
        // Who: a user, a registered device, the system, or Super Admin support access.
        $table->string('actor_type', 20);
        $table->uuid('actor_id')->nullable();
        $table->uuid('device_id')->nullable();
        // What, e.g. "company.created", and on what.
        $table->string('action', 100);
        $table->string('subject_type', 100)->nullable();
        $table->uuid('subject_id')->nullable();
        $table->jsonb('old_values')->nullable();
        $table->jsonb('new_values')->nullable();
        // Request ID, IP address, user agent, support-access reason.
        $table->jsonb('context')->nullable();
        $table->char('prev_hash', 64);
        $table->char('hash', 64);
    }

    private function checks(string $table): void
    {
        DB::statement(<<<SQL
            ALTER TABLE public.{$table}
                ADD CONSTRAINT {$table}_seq_check CHECK (seq >= 1),
                ADD CONSTRAINT {$table}_actor_type_check CHECK (actor_type IN ('user', 'device', 'system', 'support')),
                ADD CONSTRAINT {$table}_hash_check CHECK (hash ~ '^[0-9a-f]{64}$' AND prev_hash ~ '^[0-9a-f]{64}$')
            SQL);
    }
};
