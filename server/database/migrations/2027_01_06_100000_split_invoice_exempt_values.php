<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Taxable value apart from exempt, nil-rated and non-GST values
 * (ADR 0035 §10): a bill's taxable value is only what GST is charged on,
 * and GSTR-1 (Table 8) reports the others separately.
 *
 * sales_invoices gains exempt_paise, nil_rated_paise and non_gst_paise,
 * and the total check counts them. sales_invoice_lines gains tax_kind,
 * so a line keeps what it was taxed as, whatever its rate becomes later.
 *
 * Expand-safe: NOT NULL with defaults (0, "taxable"), and the replaced
 * total check still holds for what the previous release writes (zeros).
 * The previous release saves no invoices outside tests in any case: W2
 * is the first to save one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoices
                ADD COLUMN exempt_paise bigint NOT NULL DEFAULT 0,
                ADD COLUMN nil_rated_paise bigint NOT NULL DEFAULT 0,
                ADD COLUMN non_gst_paise bigint NOT NULL DEFAULT 0,
                ADD CONSTRAINT sales_invoices_untaxed_check CHECK (exempt_paise >= 0 AND nil_rated_paise >= 0 AND non_gst_paise >= 0),
                DROP CONSTRAINT sales_invoices_total_check,
                ADD CONSTRAINT sales_invoices_total_check CHECK (
                    total_paise = taxable_paise + exempt_paise + nil_rated_paise + non_gst_paise
                        + cgst_paise + sgst_paise + igst_paise + cess_paise + round_off_paise
                )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoice_lines
                ADD COLUMN tax_kind varchar(10) NOT NULL DEFAULT 'taxable',
                ADD CONSTRAINT sales_invoice_lines_tax_kind_check CHECK (
                    tax_kind IN ('taxable', 'exempt', 'nil_rated', 'non_gst')
                    AND (tax_kind = 'taxable' OR (
                        tax_rate = 0 AND cess_rate = 0 AND rate_above IS NULL
                        AND cgst_paise = 0 AND sgst_paise = 0 AND igst_paise = 0 AND cess_paise = 0
                    ))
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE public.sales_invoice_lines DROP COLUMN IF EXISTS tax_kind');
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoices
                DROP CONSTRAINT sales_invoices_total_check,
                DROP COLUMN IF EXISTS exempt_paise,
                DROP COLUMN IF EXISTS nil_rated_paise,
                DROP COLUMN IF EXISTS non_gst_paise,
                ADD CONSTRAINT sales_invoices_total_check CHECK (
                    total_paise = taxable_paise + cgst_paise + sgst_paise + igst_paise + cess_paise + round_off_paise
                )
            SQL);
    }
};
