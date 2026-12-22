<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One more kind of import (ADR 0033, amendment of 22 Dec 2026): packs,
 * each added through ItemService.
 *
 * Expand-only: the check accepts the old kinds too, so the previous
 * release still works during a deploy or after a rollback. That release
 * doesn't know packs: it has no page for them, and a queued job for one
 * fails and stops the import, which carries on once the new release is
 * back.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.imports
                DROP CONSTRAINT imports_kind_check,
                ADD CONSTRAINT imports_kind_check CHECK (kind IN ('items', 'parties', 'opening_stock', 'opening_balances', 'packs'))
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.imports
                DROP CONSTRAINT imports_kind_check,
                ADD CONSTRAINT imports_kind_check CHECK (kind IN ('items', 'parties', 'opening_stock', 'opening_balances'))
            SQL);
    }
};
