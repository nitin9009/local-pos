<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Web counters (ADR 0035 §3, settled in W1).
 *
 * counters.kind: "device" (a PC with the counter app, numbering its own
 * bills) or "web" (the web counter in the browser, numbered by the
 * server). Chosen when the counter is created and never changed: each
 * kind numbers differently. To switch, create a new counter with a new
 * code and archive the old one.
 *
 * Expand-safe: NOT NULL with a default, so the previous release's inserts
 * get "device". On PostgreSQL 10 the default rewrites the table, which is
 * harmless for a table this small.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE public.counters ADD COLUMN kind varchar(10) NOT NULL DEFAULT 'device'");
        DB::statement("ALTER TABLE public.counters ADD CONSTRAINT counters_kind_check CHECK (kind IN ('device', 'web'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.counters DROP COLUMN IF EXISTS kind');
    }
};
