<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Godowns: stock locations of a branch (architecture §7, INV-03).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('godowns', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            $table->string('name', 150);
            $table->string('code', 10);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['branch_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('godowns');
    }
};
