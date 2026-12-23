<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The shop's details as printed (ADR 0043, S8): a bill or credit note
 * keeps the trade name, legal name, address and signatory it was issued
 * with, so a copy printed later shows them as issued (CGST Rule 46(a)).
 * The GSTIN and state are columns already.
 *
 * Expand-only: four nullable columns on each table. The previous
 * release never writes them; a document saved without them (every one
 * before this release) prints today's details, marked as such. The
 * tables stay insert-only: nothing fills the older rows.
 */
return new class extends Migration
{
    private const TABLES = ['sales_invoices', 'sales_credit_notes'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement(<<<SQL
                ALTER TABLE public.{$table}
                    ADD COLUMN shop_name varchar(200) NULL,
                    ADD COLUMN shop_legal_name varchar(200) NULL,
                    ADD COLUMN shop_address text NULL,
                    ADD COLUMN signatory_name varchar(60) NULL,
                    ADD CONSTRAINT {$table}_shop_address_check CHECK (char_length(shop_address) <= 500)
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement(<<<SQL
                ALTER TABLE public.{$table}
                    DROP CONSTRAINT IF EXISTS {$table}_shop_address_check,
                    DROP COLUMN IF EXISTS signatory_name,
                    DROP COLUMN IF EXISTS shop_address,
                    DROP COLUMN IF EXISTS shop_legal_name,
                    DROP COLUMN IF EXISTS shop_name
                SQL);
        }
    }
};
