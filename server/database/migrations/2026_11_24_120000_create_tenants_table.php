<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenants: the customer accounts (ADR 0007, ADR 0014).
 *
 * A platform table. It has no row-level security, because the platform
 * (Super Admin, sign-in, invitations) must find tenants before any tenant
 * context exists. Only platform and identity code reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 150);
            $table->string('status', 20)->default('active');
            // stancl/tenancy keeps attributes without their own column here.
            $table->jsonb('data')->nullable();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE public.tenants ADD CONSTRAINT tenants_status_check CHECK (status IN ('active', 'suspended'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
