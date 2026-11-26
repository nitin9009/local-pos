<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Users are deactivated, never deleted (ADR 0018): the audit trail and every
 * historical reference to a user must keep pointing at a real row.
 *
 * A deactivated user can't sign in, and an existing session ends at its next
 * request. The runtime user loses DELETE on users.
 *
 * Expand-only: the previous release never deletes users either (its delete
 * route is the one this release removes), and it ignores the new column.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.users ADD COLUMN deactivated_at timestamptz NULL');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.users FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Users are never deleted, so this migration is not reversed (ADR 0018).');
    }
};
