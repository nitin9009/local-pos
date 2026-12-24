<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A replaced counter PC's handover records one last number per document
 * type in each open financial year it printed in (ADR 0037 amendment): a
 * PC that billed in March and is replaced in April has numbers in two
 * years. So a handover is unique per device and series, not per device
 * and document type.
 *
 * Only relaxes a rule: the previous release, which records one per type,
 * still satisfies the new index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('counter_handovers', function (Blueprint $table): void {
            TenantSchema::unique($table, ['device_id', 'series_id']);
        });

        Schema::table('counter_handovers', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'device_id', 'doc_type']);
        });
    }

    public function down(): void
    {
        // Forward only (expand/contract); a rollback switches code, never the schema.
    }
};
