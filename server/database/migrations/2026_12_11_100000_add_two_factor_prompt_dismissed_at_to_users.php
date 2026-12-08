<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When a user last dismissed the suggestion to set up two-factor sign-in
 * (ADR 0027 amendment). It is shown again 30 days later.
 *
 * Expand-only: a nullable column the previous release ignores. No change
 * to the runtime user's rights on users.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE public.users ADD COLUMN two_factor_prompt_dismissed_at timestamptz NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.users DROP COLUMN two_factor_prompt_dismissed_at');
    }
};
