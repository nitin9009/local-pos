<?php

declare(strict_types=1);

use App\Database\TableGuards;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reinstalls every missing guard trigger (ADR 0021 amendment). On the host,
 * the previous release's 5-minute repair ran between this schema's migration
 * and the switch to the release that knew it, and dropped guard_delete on
 * einvoice_coverage_withdrawals as "not in the allowlist". Runs as the owner,
 * like every migration. Idempotent: a database with every guard is unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        TableGuards::installMissing(DB::connection());
    }

    public function down(): void
    {
        // Guards are never removed.
    }
};
