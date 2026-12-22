<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where a counter resends from (ADR 0039 §11).
 *
 * - devices.sync_accepted_through: the highest sequence number up to which
 *   the server has every entry of the device, received or held. Every push
 *   and pull answers it, and a counter that has sent beyond it resends from
 *   the next one: after a database restore, or entries lost on the way.
 * - An index on held entries by device and sequence, to walk forward.
 *
 * Expand-safe: a nullable column without a default (no rewrite on
 * PostgreSQL 10), which the previous release never reads. No backfill: an
 * empty value is worked out from the entries the first time it is asked
 * for, and a value left behind by a rollback is only ever too low, which
 * the same walk corrects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->bigInteger('sync_accepted_through')->nullable();
        });

        DB::statement('ALTER TABLE public.devices ADD CONSTRAINT devices_sync_accepted_through_check CHECK (sync_accepted_through IS NULL OR sync_accepted_through >= 0)');
        DB::statement('CREATE INDEX sync_held_entries_device_seq_index ON public.sync_held_entries (tenant_id, device_id, seq)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS public.sync_held_entries_device_seq_index');
        DB::statement('ALTER TABLE public.devices DROP COLUMN IF EXISTS sync_accepted_through');
    }
};
