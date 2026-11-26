<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Each user's interface language, English or Hindi (ADR 0019). Expand-only:
 * the previous release ignores the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE public.users ADD COLUMN locale varchar(5) NOT NULL DEFAULT 'en'");
        DB::statement("ALTER TABLE public.users ADD CONSTRAINT users_locale_check CHECK (locale IN ('en', 'hi'))");
    }

    public function down(): void
    {
        throw new LogicException('Not reversed: a rollback switches code, not schema.');
    }
};
