<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TableGuards;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chart of accounts and the books' lock (ADR 0031), one set per
 * company (GSTIN). The database makes sure that:
 *
 *  - a group's parent is in the same company and has the same nature, and
 *    an account's group is in its company: composite foreign keys;
 *  - a company has each built-in group and account once, and no two in use
 *    share a name;
 *  - nothing is deleted. companies, branches and financial_years join the
 *    never-delete tables: the books hang off them.
 *
 * Writes no rows. permissions:sync, which every deploy runs next, gives
 * existing companies their accounts and financial year, audited.
 */
return new class extends Migration
{
    private const TABLES = ['account_groups', 'accounts'];

    private const NOW_KEPT = ['companies', 'branches', 'financial_years'];

    public function up(): void
    {
        TenantSchema::create('account_groups', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->uuid('parent_id')->nullable();
            $table->string('nature', 10);
            $table->string('name', 80);
            $table->string('system_key', 40)->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            TenantSchema::unique($table, ['company_id', 'id']);
            TenantSchema::unique($table, ['company_id', 'id', 'nature'], 'account_groups_id_nature_unique');
            TenantSchema::unique($table, ['company_id', 'system_key']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.account_groups
                ADD CONSTRAINT account_groups_name_check CHECK (name <> ''),
                ADD CONSTRAINT account_groups_nature_check CHECK (nature IN ('asset', 'liability', 'income', 'expense')),
                ADD CONSTRAINT account_groups_parent_check CHECK (parent_id <> id),
                ADD CONSTRAINT account_groups_system_check CHECK (system_key IS NOT NULL OR parent_id IS NOT NULL),
                ADD CONSTRAINT account_groups_parent_foreign FOREIGN KEY (tenant_id, company_id, parent_id, nature)
                    REFERENCES public.account_groups (tenant_id, company_id, id, nature) ON DELETE RESTRICT
            SQL);

        TenantSchema::create('accounts', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->uuid('group_id');
            $table->string('name', 100);
            $table->string('system_key', 40)->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            // Voucher lines will reference this: an account of their company.
            TenantSchema::unique($table, ['company_id', 'id']);
            TenantSchema::unique($table, ['company_id', 'system_key']);
            $table->index(['tenant_id', 'company_id', 'group_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.accounts
                ADD CONSTRAINT accounts_name_check CHECK (name <> ''),
                ADD CONSTRAINT accounts_group_foreign FOREIGN KEY (tenant_id, company_id, group_id)
                    REFERENCES public.account_groups (tenant_id, company_id, id) ON DELETE RESTRICT
            SQL);

        foreach (self::TABLES as $name) {
            DB::statement("CREATE UNIQUE INDEX {$name}_name_unique ON public.{$name} (tenant_id, company_id, lower(name)) WHERE archived_at IS NULL");
        }

        // Nothing may be posted on or before this day; null is not locked.
        Schema::table('companies', function (Blueprint $table): void {
            $table->date('books_locked_through')->nullable();
        });

        // guard_delete on the tables that join the never-delete list.
        TableGuards::installMissing(DB::connection());

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            $tables = implode(', ', array_map(fn (string $name): string => "public.{$name}", [...self::TABLES, ...self::NOW_KEPT]));
            DB::statement("REVOKE DELETE, TRUNCATE ON {$tables} FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Accounts are kept; not reversed (expand/contract).');
    }
};
