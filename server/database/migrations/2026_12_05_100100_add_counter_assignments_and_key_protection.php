<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cashiers at a counter (ADR 0023 §1), and where a device keeps its keys
 * (ADR 0023 §6). Expand only: new nullable columns, a wider unique index.
 *
 * - membership_roles.counter_id: a counter-scoped role given at one
 *   counter. The assignment keeps the counter's branch too, enforced by a
 *   composite foreign key to counters (tenant_id, branch_id, id), so branch
 *   checks keep working and a counter can't be paired with another branch.
 * - The assignment unique index gains counter_id: the old one would refuse
 *   the same role at two counters of one branch.
 * - devices.key_protection: 'tpm' or 'software', as the device reports it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.counters ADD CONSTRAINT counters_tenant_id_branch_id_id_unique UNIQUE (tenant_id, branch_id, id)');

        DB::statement('ALTER TABLE public.membership_roles ADD COLUMN counter_id uuid NULL');
        DB::statement(<<<'SQL'
            ALTER TABLE public.membership_roles
                ADD CONSTRAINT membership_roles_tenant_id_branch_id_counter_id_foreign
                    FOREIGN KEY (tenant_id, branch_id, counter_id) REFERENCES public.counters (tenant_id, branch_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT membership_roles_counter_needs_branch_check CHECK (counter_id IS NULL OR branch_id IS NOT NULL)
            SQL);

        // PostgreSQL 10 has no NULLS NOT DISTINCT, so the optional scope is coalesced.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX membership_roles_assignment_scope_unique ON public.membership_roles (
                tenant_id, membership_id, role_id,
                coalesce(company_id, '00000000-0000-0000-0000-000000000000'::uuid),
                coalesce(branch_id, '00000000-0000-0000-0000-000000000000'::uuid),
                coalesce(counter_id, '00000000-0000-0000-0000-000000000000'::uuid)
            )
            SQL);
        DB::statement('DROP INDEX public.membership_roles_assignment_unique');

        DB::statement('ALTER TABLE public.devices ADD COLUMN key_protection varchar(10) NULL');
        DB::statement("ALTER TABLE public.devices ADD CONSTRAINT devices_key_protection_check CHECK (key_protection IS NULL OR key_protection IN ('tpm', 'software'))");
    }

    public function down(): void
    {
        throw new LogicException('Not reversed: counter assignments are kept (expand/contract).');
    }
};
