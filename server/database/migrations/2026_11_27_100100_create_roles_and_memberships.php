<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permission catalogue, roles and tenant memberships (ADR 0004, 0007, 0018).
 *
 * - permissions (platform): the catalogue, synced from config/permissions.php
 *   by `php artisan permissions:sync`. Never typed in by hand. Keys removed
 *   from code are retired, not deleted, so old grants stay explainable.
 * - roles, role_permissions, memberships, membership_roles: tenant tables
 *   made with TenantSchema (forced row-level security, composite keys).
 * - Roles are archived and memberships deactivated, never deleted: the
 *   runtime user has no DELETE on them. Role permissions and role
 *   assignments can be removed; the audit log records each removal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table): void {
            $table->string('key', 100)->primary();
            $table->string('scope', 10);
            $table->string('group', 50);
            $table->text('description');
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE public.permissions ADD CONSTRAINT permissions_scope_check CHECK (scope IN ('tenant', 'platform'))");

        TenantSchema::create('roles', function (Blueprint $table): void {
            $table->string('name', 100);
            // Set for the system roles: admin, manager, accountant, inventory, cashier.
            $table->string('system_key', 30)->nullable();
            // 2 Admin; 3 Manager, Accountant, Inventory staff; 4 Cashier (ADR 0004).
            $table->smallInteger('level');
            // Where an assignment of the role applies: the whole tenant, one
            // company, one branch, or one counter (counters arrive in PR-09).
            $table->string('scope_type', 10);
            $table->boolean('requires_two_factor')->default(false);
            // Discount, edit-window, return and cost-visibility limits (config/permissions.php).
            $table->jsonb('limits');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.roles
                ADD CONSTRAINT roles_level_check CHECK (level BETWEEN 2 AND 4),
                ADD CONSTRAINT roles_scope_type_check CHECK (scope_type IN ('tenant', 'company', 'branch', 'counter')),
                ADD CONSTRAINT roles_system_key_check CHECK (system_key IS NULL OR system_key IN ('admin', 'manager', 'accountant', 'inventory', 'cashier'))
            SQL);
        DB::statement('CREATE UNIQUE INDEX roles_tenant_id_name_unique ON public.roles (tenant_id, lower(name))');
        DB::statement('CREATE UNIQUE INDEX roles_tenant_id_system_key_unique ON public.roles (tenant_id, system_key) WHERE system_key IS NOT NULL');

        TenantSchema::create('role_permissions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'role_id', 'roles');
            $table->string('permission_key', 100);
            $table->foreign('permission_key')->references('key')->on('permissions')->restrictOnDelete();
            $table->timestampsTz();

            TenantSchema::unique($table, ['role_id', 'permission_key']);
        });

        TenantSchema::create('memberships', function (Blueprint $table): void {
            $table->uuid('user_id');
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->string('status', 15)->default('active');
            // The tenant owner: the one Admin who can manage other Admins (ADR 0004).
            $table->boolean('is_owner')->default(false);
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['user_id']);
        });
        DB::statement("ALTER TABLE public.memberships ADD CONSTRAINT memberships_status_check CHECK (status IN ('active', 'deactivated'))");
        // At most one owner per tenant.
        DB::statement('CREATE UNIQUE INDEX memberships_tenant_id_owner_unique ON public.memberships (tenant_id) WHERE is_owner');

        TenantSchema::create('membership_roles', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'membership_id', 'memberships');
            TenantSchema::foreignUuid($table, 'role_id', 'roles');
            // Where the assignment applies, for a company- or branch-scoped role.
            TenantSchema::foreignUuid($table, 'company_id', 'companies')->nullable();
            TenantSchema::foreignUuid($table, 'branch_id', 'branches')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE public.membership_roles ADD CONSTRAINT membership_roles_one_scope_check CHECK (company_id IS NULL OR branch_id IS NULL)');
        // PostgreSQL 10 has no NULLS NOT DISTINCT, so the optional scope is coalesced.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX membership_roles_assignment_unique ON public.membership_roles (
                tenant_id, membership_id, role_id,
                coalesce(company_id, '00000000-0000-0000-0000-000000000000'::uuid),
                coalesce(branch_id, '00000000-0000-0000-0000-000000000000'::uuid)
            )
            SQL);

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.permissions, public.roles, public.memberships FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Roles and memberships are never dropped (ADR 0018).');
    }
};
