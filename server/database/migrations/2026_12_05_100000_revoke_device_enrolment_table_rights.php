<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Contract step of the ADR 0022 amendment: the runtime user reads and uses
 * sign-up codes only through platform_device_enrolment() and
 * platform_claim_device_enrolment(), so it loses SELECT, UPDATE and
 * DELETE on device_enrolments and keeps INSERT, to create codes. Used and
 * expired codes are kept for the record (guard_delete).
 *
 * The previous release (#35) already uses only the functions and INSERT.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A fresh database already has it: the 2026_12_03 migration's
        // TableGuards::protect() reads today's NEVER_DELETE. The hosted one doesn't.
        DB::statement('DROP TRIGGER IF EXISTS guard_delete ON public.device_enrolments');
        DB::statement('CREATE TRIGGER guard_delete BEFORE DELETE ON public.device_enrolments FOR EACH STATEMENT EXECUTE PROCEDURE public.guard_delete()');

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE SELECT, UPDATE, DELETE, TRUNCATE ON public.device_enrolments FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Not reversed: the runtime user never needs table rights on device_enrolments again.');
    }
};
