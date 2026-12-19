<?php

declare(strict_types=1);

use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Importing items and parties from a CSV file (ADR 0033).
 *
 * imports: one per uploaded file. The file itself is never kept, only its
 * name, size and SHA-256. A file with errors is kept as `invalid` with its
 * errors (line, column, a translated reason; never a value), so the page
 * can list them. A clean file is `ready` for 24 hours, then `running`
 * once confirmed, and `done` (or `stopped`, to carry on later).
 *
 * import_rows: one per record to create (an item with its variant rows,
 * or a party), in file order, with the values as they will be saved. A
 * parties file's values, and its reasons (which may quote a party), are
 * cleared 7 days after the import finishes (imports:prune); what was done
 * is kept.
 *
 * Expand-only: two new tables the previous release never reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('imports', function (Blueprint $table): void {
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('file_name', 255);
            $table->integer('file_bytes');
            $table->char('sha256', 64);
            // The language reasons are written in: the uploader's.
            $table->string('locale', 5);
            // Data lines in the file, and records they make.
            $table->integer('line_count');
            $table->integer('record_count');
            $table->integer('created_count')->default(0);
            $table->integer('skipped_count')->default(0);
            $table->integer('failed_count')->default(0);
            // [{line, column, message}], at most LineErrors::KEPT.
            $table->jsonb('errors')->nullable();
            $table->integer('error_count')->default(0);
            // What the preview found: new categories, brands or groups.
            $table->jsonb('summary')->nullable();
            // Why a running import stopped, translated.
            $table->string('stopped_because', 500)->nullable();
            $table->uuid('created_by');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('contacts_cleared_at')->nullable();
            $table->timestampsTz();

            // The latest imports of a kind, and "this file was imported on".
            $table->index(['tenant_id', 'kind', 'id']);
            $table->index(['tenant_id', 'sha256']);
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.imports
                ADD CONSTRAINT imports_kind_check CHECK (kind IN ('items', 'parties')),
                ADD CONSTRAINT imports_status_check CHECK (status IN ('invalid', 'ready', 'expired', 'running', 'done', 'stopped'))
            SQL);

        TenantSchema::create('import_rows', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'import_id', 'imports');
            $table->integer('position');
            // The file's lines this record came from (2 is the first after the header).
            $table->integer('first_line');
            $table->integer('last_line');
            $table->string('status', 20);
            // The values to save; null once a party's contacts are cleared.
            $table->jsonb('data')->nullable();
            // An existing record it matched, and which columns differ (names only).
            $table->uuid('existing_id')->nullable();
            $table->jsonb('differs')->nullable();
            // What it created.
            $table->uuid('record_id')->nullable();
            $table->string('message', 500)->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['import_id', 'position']);
        });
        DB::statement("ALTER TABLE public.import_rows ADD CONSTRAINT import_rows_status_check CHECK (status IN ('pending', 'skip', 'created', 'skipped', 'failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('imports');
    }
};
