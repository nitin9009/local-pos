<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branches: shops or outlets of a company (architecture §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('branches', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->string('name', 150);
            $table->string('code', 10);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
