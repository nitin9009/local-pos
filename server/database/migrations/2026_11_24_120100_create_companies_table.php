<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Companies: one legal entity and, when registered, one GSTIN (architecture §7).
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('companies', function (Blueprint $table): void {
            $table->string('name', 150);
            $table->string('legal_name', 200)->nullable();
            // Optional: unregistered businesses have no GSTIN.
            $table->char('gstin', 15)->nullable();
            // GST state code, e.g. 07 for Delhi, 27 for Maharashtra.
            $table->char('state_code', 2);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        // GSTIN format: 2-digit state code, PAN (5 letters, 4 digits, 1 letter),
        // entity number, 'Z', check character. The check character itself is
        // verified in the application (PR-10). The state code must match.
        DB::statement(<<<'SQL'
            ALTER TABLE public.companies
                ADD CONSTRAINT companies_state_code_check CHECK (state_code ~ '^[0-9]{2}$'),
                ADD CONSTRAINT companies_gstin_format_check CHECK (
                    gstin IS NULL OR gstin ~ '^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$'
                ),
                ADD CONSTRAINT companies_gstin_state_check CHECK (gstin IS NULL OR left(gstin, 2) = state_code)
            SQL);

        // One company per GSTIN within a tenant. Never unique across tenants:
        // the error would reveal that another tenant has that GSTIN.
        DB::statement('CREATE UNIQUE INDEX companies_tenant_id_gstin_unique ON public.companies (tenant_id, gstin) WHERE gstin IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
