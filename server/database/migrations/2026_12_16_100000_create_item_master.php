<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * The item master (ADR 0028): categories, brands, items, variants, packs
 * and barcodes. Tenant tables under FORCE row-level security, all
 * archived, never deleted: guard_delete holds while cPanel's re-grant is
 * in place (ADR 0021).
 *
 * Every item has one default variant; prices, barcodes and (later) stock
 * attach to variants. Quantities and pack factors have 3 decimal places.
 * Each table has (tenant_id, updated_at) for counter sync.
 *
 * Writes no rows, so no audit entries.
 */
return new class extends Migration
{
    private const TABLES = ['item_categories', 'brands', 'items', 'item_variants', 'item_packs', 'item_barcodes'];

    public function up(): void
    {
        TenantSchema::create('item_categories', function (Blueprint $table): void {
            $table->string('name', 60);
            TenantSchema::foreignUuid($table, 'parent_id', 'item_categories')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE public.item_categories ADD CONSTRAINT item_categories_parent_check CHECK (parent_id <> id)');
        // Unique under the same parent; PostgreSQL 10 has no NULLS NOT
        // DISTINCT, so top-level names get their own index.
        DB::statement('CREATE UNIQUE INDEX item_categories_tenant_id_top_name_unique ON public.item_categories (tenant_id, lower(name)) WHERE parent_id IS NULL AND archived_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX item_categories_tenant_id_parent_name_unique ON public.item_categories (tenant_id, parent_id, lower(name)) WHERE parent_id IS NOT NULL AND archived_at IS NULL');

        TenantSchema::create('brands', function (Blueprint $table): void {
            $table->string('name', 60);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX brands_tenant_id_name_unique ON public.brands (tenant_id, lower(name)) WHERE archived_at IS NULL');

        TenantSchema::create('items', function (Blueprint $table): void {
            $table->string('name', 120);
            $table->string('kind', 8);
            TenantSchema::foreignUuid($table, 'category_id', 'item_categories')->nullable();
            TenantSchema::foreignUuid($table, 'brand_id', 'brands')->nullable();
            $table->string('hsn_code', 8)->nullable();
            $table->foreign('hsn_code')->references('code')->on('hsn_codes')->restrictOnDelete();
            TenantSchema::foreignUuid($table, 'tax_rate_id', 'tax_rates');
            TenantSchema::foreignUuid($table, 'base_unit_id', 'units');
            $table->boolean('prices_include_tax');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            // Filters by =, paged on id (ADR 0028 §7).
            $table->index(['tenant_id', 'category_id', 'id']);
            $table->index(['tenant_id', 'brand_id', 'id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.items
                ADD CONSTRAINT items_kind_check CHECK (kind IN ('goods', 'service')),
                ADD CONSTRAINT items_hsn_code_check CHECK (hsn_code ~ '^[0-9]{4}([0-9]{2}){0,2}$')
            SQL);

        TenantSchema::create('item_variants', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'item_id', 'items');
            $table->string('sku', 40)->nullable();
            $table->jsonb('options')->default('{}');
            $table->bigInteger('mrp_paise')->nullable();
            $table->bigInteger('sale_price_paise');
            $table->bigInteger('cost_paise')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'item_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.item_variants
                ADD CONSTRAINT item_variants_prices_check CHECK (sale_price_paise >= 0 AND mrp_paise >= 0 AND cost_paise >= 0),
                ADD CONSTRAINT item_variants_sku_check CHECK (sku ~ '^[!-~]{1,40}$' AND sku = upper(sku)),
                ADD CONSTRAINT item_variants_options_check CHECK (jsonb_typeof(options) = 'object')
            SQL);
        DB::statement('CREATE UNIQUE INDEX item_variants_tenant_id_sku_unique ON public.item_variants (tenant_id, sku) WHERE sku IS NOT NULL AND archived_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX item_variants_tenant_id_default_unique ON public.item_variants (tenant_id, item_id) WHERE is_default');

        TenantSchema::create('item_packs', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'item_id', 'items');
            TenantSchema::foreignUuid($table, 'unit_id', 'units');
            $table->decimal('factor', 15, 3);
            $table->string('purpose', 8);
            $table->bigInteger('price_paise')->nullable();
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'item_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.item_packs
                ADD CONSTRAINT item_packs_factor_check CHECK (factor > 0),
                ADD CONSTRAINT item_packs_purpose_check CHECK (purpose IN ('sale', 'purchase', 'both')),
                ADD CONSTRAINT item_packs_price_check CHECK (price_paise >= 0)
            SQL);
        DB::statement('CREATE UNIQUE INDEX item_packs_tenant_id_pack_unique ON public.item_packs (tenant_id, item_id, unit_id, factor) WHERE archived_at IS NULL');

        TenantSchema::create('item_barcodes', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants');
            TenantSchema::foreignUuid($table, 'pack_id', 'item_packs')->nullable();
            $table->string('barcode', 32);
            $table->string('symbology', 5);
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
            $table->index(['tenant_id', 'variant_id']);
        });
        DB::statement(<<<'SQL'
            ALTER TABLE public.item_barcodes
                ADD CONSTRAINT item_barcodes_barcode_check CHECK (barcode ~ '^[!-~]{1,32}$'),
                ADD CONSTRAINT item_barcodes_symbology_check CHECK (symbology IN ('ean8', 'ean13', 'upca', 'other'))
            SQL);
        // One active barcode per business; an archived one may be reused.
        DB::statement('CREATE UNIQUE INDEX item_barcodes_tenant_id_barcode_unique ON public.item_barcodes (tenant_id, barcode) WHERE archived_at IS NULL');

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
        throw new LogicException('Masters are kept; not reversed (expand/contract).');
    }
};
