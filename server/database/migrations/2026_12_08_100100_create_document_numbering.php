<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Document numbering (ADR 0025 amendment, CGST Rule 46 (1)(b)). The
 * database, not only the application, guarantees every rule:
 *
 * - document_series (tenant): the last number used, per company, document
 *   type, financial year (its starting year) and expanded prefix. Locked
 *   while the next number is taken, so numbers are consecutive and never
 *   repeat. A new financial year is a new row, starting again at 1.
 * - document_numbers (tenant): every number issued. Unique per company
 *   (one GSTIN), document type and financial year; at most 16 characters;
 *   only A–Z, a–z, 0–9, "-" and "/". Never deleted: a number once issued
 *   stays issued, even if its document is cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('document_series', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->string('doc_type', 20);
            $table->smallInteger('financial_year');
            $table->string('prefix', 16);
            $table->bigInteger('last_number')->default(0);
            $table->timestampsTz();

            TenantSchema::unique($table, ['company_id', 'doc_type', 'financial_year', 'prefix']);
        });

        TenantSchema::create('document_numbers', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->string('doc_type', 20);
            $table->smallInteger('financial_year');
            $table->string('number', 16);
            TenantSchema::foreignUuid($table, 'counter_id', 'counters')->nullable();
            $table->timestampTz('issued_at');
            $table->timestampsTz();

            TenantSchema::unique($table, ['company_id', 'financial_year', 'doc_type', 'number']);
        });

        foreach (['document_series' => 'last_number >= 0', 'document_numbers' => "char_length(number) BETWEEN 1 AND 16 AND number ~ '^[A-Za-z0-9/-]+\$'"] as $table => $check) {
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_rule46_check CHECK ({$check})");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN ('sales_invoice'))");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_financial_year_check CHECK (financial_year BETWEEN 2000 AND 2999)");
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.document_series, public.document_numbers FROM {$runtime}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('document_numbers');
        Schema::dropIfExists('document_series');
    }
};
