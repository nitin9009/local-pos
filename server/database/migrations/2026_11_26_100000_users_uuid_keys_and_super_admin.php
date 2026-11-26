<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Users get UUIDv7 keys, a Super Admin flag and case-insensitive unique email
 * addresses (ADR 0017).
 *
 * - The starter kit created users.id as bigint. Every other key is a UUIDv7
 *   (TDR-5), and audit entries record their actor as a UUID (ADR 0015), so
 *   users.id and sessions.user_id become uuid. The conversion is
 *   deterministic, so it would keep any existing row; no user can exist yet,
 *   because sign-up is off (ADR 0012).
 * - is_super_admin marks platform administrators (ADR 0004), who must use
 *   two-factor sign-in. Roles and tenant memberships follow in PR-07.
 * - Email addresses are unique regardless of case (ADR 0007). Fortify also
 *   stores them in lower case.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sessions
                ALTER COLUMN user_id TYPE uuid
                USING CASE WHEN user_id IS NULL THEN NULL ELSE lpad(to_hex(user_id), 32, '0')::uuid END
            SQL);

        DB::statement('ALTER TABLE public.users ALTER COLUMN id DROP DEFAULT');
        DB::statement("ALTER TABLE public.users ALTER COLUMN id TYPE uuid USING lpad(to_hex(id), 32, '0')::uuid");
        DB::statement('DROP SEQUENCE IF EXISTS public.users_id_seq');

        DB::statement('ALTER TABLE public.users ADD COLUMN is_super_admin boolean NOT NULL DEFAULT false');
        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON public.users (lower(email))');
    }

    public function down(): void
    {
        // migrate:rollback is blocked (CLAUDE.md); UUIDs can't go back to bigint.
        throw new LogicException('User keys are not converted back to bigint.');
    }
};
