<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A loan account per director (ADR 0044 amendment D, S7b-3c part 2).
 *
 * - company_directors: a company's directors, each with their own account
 *   in the built-in group Directors' loan accounts. Archived, never
 *   deleted; synced to counters (ID, company, name, archived only), so it
 *   carries sync_seq and sync_xid from its sync_stamp trigger.
 * - shift_cash_moves.director_id: whose loan an owner's move is, for a
 *   company whose owners are directors. Null for anything else, and for
 *   moves recorded before.
 * - shift_cash_move_holds: two new reasons, director_not_named and
 *   unknown_director, with the director ID as recorded (no foreign key:
 *   it may not exist).
 * - shift_cash_move_decisions.director_id: the director an Admin chose.
 *
 * Expand only: a new table, new nullable columns and a wider check. The
 * previous release writes nothing they refuse.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantSchema::create('company_directors', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->string('name', 100);
            // Director Identification Number: 8 digits; never sent to a counter.
            $table->string('din', 8)->nullable();
            TenantSchema::foreignUuid($table, 'account_id', 'accounts');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['account_id']);
            $table->index(['tenant_id', 'company_id']);
        });

        DB::statement('CREATE UNIQUE INDEX company_directors_tenant_id_name_unique ON public.company_directors (tenant_id, company_id, lower(name)) WHERE archived_at IS NULL');
        DB::statement("ALTER TABLE public.company_directors ADD CONSTRAINT company_directors_din_check CHECK (din IS NULL OR din ~ '^[0-9]{8}$')");

        // Synced to counters (ADR 0038).
        DB::statement('ALTER TABLE public.company_directors ADD COLUMN sync_seq bigint, ADD COLUMN sync_xid bigint');
        DB::statement('CREATE TRIGGER sync_stamp BEFORE INSERT OR UPDATE ON public.company_directors FOR EACH ROW EXECUTE PROCEDURE public.stamp_sync_version()');
        DB::statement('CREATE INDEX company_directors_tenant_id_sync_seq_index ON public.company_directors (tenant_id, sync_seq)');
        DB::statement('CREATE INDEX company_directors_tenant_id_sync_xid_index ON public.company_directors (tenant_id, sync_xid)');

        Schema::table('shift_cash_moves', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'director_id', 'company_directors')->nullable();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_moves ADD CONSTRAINT shift_cash_moves_director_check
                CHECK (director_id IS NULL OR reason IN ('owner_drawings', 'owner_capital'))
            SQL);

        Schema::table('shift_cash_move_holds', function (Blueprint $table): void {
            $table->uuid('recorded_director_id')->nullable();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.shift_cash_move_holds
                DROP CONSTRAINT shift_cash_move_holds_reason_check,
                ADD CONSTRAINT shift_cash_move_holds_reason_check CHECK (reason IN ('account_not_chosen', 'unknown_account', 'account_archived', 'no_open_year', 'director_not_named', 'unknown_director'))
            SQL);

        Schema::table('shift_cash_move_decisions', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'director_id', 'company_directors')->nullable();
        });

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            DB::statement("REVOKE DELETE, TRUNCATE ON public.company_directors FROM {$runtime}");
        }
    }

    public function down(): void
    {
        // Forward only (expand/contract).
    }
};
