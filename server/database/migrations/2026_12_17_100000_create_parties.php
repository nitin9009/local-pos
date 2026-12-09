<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Customers and suppliers (ADR 0029): one parties table with a flag for
 * each, shared by every company of the business, and customer groups.
 * Tenant tables under FORCE row-level security; archived (or anonymised),
 * never deleted: guard_delete holds while cPanel's re-grant is in place
 * (ADR 0021).
 *
 * The database enforces what the GST rules make certain:
 *  - a registered party (regular, composition, SEZ unit or developer) has
 *    a GSTIN, and its state is the GSTIN's first two digits;
 *  - an unregistered, consumer or overseas party has no GSTIN, and an
 *    overseas party's state is 96 Foreign Country;
 *  - one active party per GSTIN; the phone is E.164 (+91 and 10 digits),
 *    and is not unique;
 *  - an anonymised party is archived.
 *
 * Writes no rows, so no audit entries.
 */
return new class extends Migration
{
    private const TABLES = ['customer_groups', 'parties'];

    public function up(): void
    {
        TenantSchema::create('customer_groups', function (Blueprint $table): void {
            $table->string('name', 60);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE public.customer_groups ADD CONSTRAINT customer_groups_name_check CHECK (name <> '')");
        DB::statement('CREATE UNIQUE INDEX customer_groups_tenant_id_name_unique ON public.customer_groups (tenant_id, lower(name)) WHERE archived_at IS NULL');

        TenantSchema::create('parties', function (Blueprint $table): void {
            $table->string('name', 120);
            $table->boolean('is_customer');
            $table->boolean('is_supplier');
            $table->string('registration_type', 16);
            $table->string('gstin', 15)->nullable();
            $table->char('state_code', 2);
            $table->foreign('state_code')->references('code')->on('gst_states')->restrictOnDelete();
            TenantSchema::foreignUuid($table, 'customer_group_id', 'customer_groups')->nullable();
            // Personal data (ADR 0029 §5): audited by name only, kept out of
            // logs, blanked by anonymising.
            $table->string('phone', 13)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('address', 250)->nullable();
            $table->string('city', 60)->nullable();
            $table->char('pin_code', 6)->nullable();
            // Stored now; billing enforces them from Phase 2.
            $table->bigInteger('credit_limit_paise')->nullable();
            $table->smallInteger('credit_days')->nullable();
            $table->timestampTz('anonymised_at')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            // Filters by =, paged on id.
            $table->index(['tenant_id', 'customer_group_id', 'id']);
            // A duplicate phone is a warning, found by =.
            $table->index(['tenant_id', 'phone']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.parties
                ADD CONSTRAINT parties_name_check CHECK (name <> ''),
                ADD CONSTRAINT parties_kind_check CHECK (is_customer OR is_supplier),
                ADD CONSTRAINT parties_registration_type_check CHECK (registration_type IN ('regular', 'composition', 'unregistered', 'consumer', 'sez_unit', 'sez_developer', 'overseas')),
                ADD CONSTRAINT parties_gstin_check CHECK (gstin ~ '^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$'),
                ADD CONSTRAINT parties_gstin_required_check CHECK ((registration_type IN ('regular', 'composition', 'sez_unit', 'sez_developer')) = (gstin IS NOT NULL)),
                ADD CONSTRAINT parties_gstin_state_check CHECK (gstin IS NULL OR substr(gstin, 1, 2) = state_code),
                ADD CONSTRAINT parties_overseas_state_check CHECK ((registration_type = 'overseas') = (state_code = '96')),
                ADD CONSTRAINT parties_phone_check CHECK (phone ~ '^\+91[1-9][0-9]{9}$'),
                ADD CONSTRAINT parties_pin_code_check CHECK (pin_code ~ '^[1-9][0-9]{5}$'),
                ADD CONSTRAINT parties_credit_limit_check CHECK (credit_limit_paise >= 0),
                ADD CONSTRAINT parties_credit_days_check CHECK (credit_days BETWEEN 0 AND 365),
                ADD CONSTRAINT parties_group_check CHECK (customer_group_id IS NULL OR is_customer),
                ADD CONSTRAINT parties_anonymised_check CHECK (anonymised_at IS NULL OR archived_at IS NOT NULL)
            SQL);
        // One active party per GSTIN; an archived one may be added again.
        DB::statement('CREATE UNIQUE INDEX parties_tenant_id_gstin_unique ON public.parties (tenant_id, gstin) WHERE gstin IS NOT NULL AND archived_at IS NULL');

        // Counter sync reads what changed since its last pull: a timestamp
        // range, leakproof, so the index works under row-level security.
        foreach (self::TABLES as $name) {
            DB::statement("CREATE INDEX {$name}_tenant_id_updated_at_index ON public.{$name} (tenant_id, updated_at)");
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            $tables = implode(', ', array_map(fn (string $name): string => "public.{$name}", self::TABLES));
            DB::statement("REVOKE DELETE, TRUNCATE ON {$tables} FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('Parties are kept; not reversed (expand/contract).');
    }
};
