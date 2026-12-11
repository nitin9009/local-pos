<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Price lists (ADR 0030): a list takes an optional percentage off the
 * normal price, and may fix the price of a variant, or of a pack of it.
 * Customer groups buy at a list's prices. Tenant tables under FORCE
 * row-level security; archived, never deleted: guard_delete holds while
 * cPanel's re-grant is in place (ADR 0021).
 *
 *  - discount_basis_points: 1 to 9999 (0.01% to 99.99%), or NULL for none;
 *  - one price per list and variant, and one per list, variant and pack:
 *    two partial unique indexes, because PostgreSQL 10 has no NULLS NOT
 *    DISTINCT. They cover archived rows too: a price set again reuses its
 *    row.
 *
 * customer_groups.price_list_id is nullable and new, so the previous
 * release works unchanged (expand only). Writes no rows, so no audit
 * entries.
 */
return new class extends Migration
{
    private const TABLES = ['price_lists', 'price_list_prices'];

    public function up(): void
    {
        TenantSchema::create('price_lists', function (Blueprint $table): void {
            $table->string('name', 60);
            $table->integer('discount_basis_points')->nullable();
            $table->boolean('round_to_rupee')->default(false);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.price_lists
                ADD CONSTRAINT price_lists_name_check CHECK (name <> ''),
                ADD CONSTRAINT price_lists_discount_check CHECK (discount_basis_points BETWEEN 1 AND 9999)
            SQL);
        DB::statement('CREATE UNIQUE INDEX price_lists_tenant_id_name_unique ON public.price_lists (tenant_id, lower(name)) WHERE archived_at IS NULL');

        TenantSchema::create('price_list_prices', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'price_list_id', 'price_lists');
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants');
            // NULL: the price of one base unit. Else of one of that pack.
            TenantSchema::foreignUuid($table, 'pack_id', 'item_packs')->nullable();
            $table->bigInteger('price_paise');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            // Every list's price of an item's variants.
            $table->index(['tenant_id', 'variant_id']);
        });
        DB::statement('ALTER TABLE public.price_list_prices ADD CONSTRAINT price_list_prices_price_check CHECK (price_paise >= 0)');
        DB::statement('CREATE UNIQUE INDEX price_list_prices_variant_unique ON public.price_list_prices (tenant_id, price_list_id, variant_id) WHERE pack_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX price_list_prices_pack_unique ON public.price_list_prices (tenant_id, price_list_id, variant_id, pack_id) WHERE pack_id IS NOT NULL');

        Schema::table('customer_groups', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'price_list_id', 'price_lists')->nullable();
        });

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
        throw new LogicException('Price lists are kept; not reversed (expand/contract).');
    }
};
