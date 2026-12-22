<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Sales invoices and their lines (ADR 0036, amendment of 22 Dec 2026).
 *
 * An issued invoice never changes: it is credited (S4), not edited. Each
 * line keeps what it was taxed at (the rate version, HSN or SAC code,
 * applied rate, cess, slab, tax basis and UQC), so a later rate change or
 * a reprint never alters it. The buyer's name, GSTIN and address are
 * copied too (ADR 0029 §5).
 *
 * Nothing writes them yet: S3 saves an invoice with its voucher, through
 * App\Sales\InvoiceStore. The runtime user may only read and insert, and
 * each table has its own BEFORE UPDATE trigger and guard_delete (ADR 0021).
 */
return new class extends Migration
{
    private const TABLES = ['sales_invoices', 'sales_invoice_lines'];

    public function up(): void
    {
        TenantSchema::create('sales_invoices', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            TenantSchema::foreignUuid($table, 'branch_id', 'branches');
            TenantSchema::foreignUuid($table, 'counter_id', 'counters');
            TenantSchema::foreignUuid($table, 'financial_year_id', 'financial_years');
            $table->string('number', 16);
            $table->date('document_date');
            $table->timestampTz('issued_at');
            TenantSchema::foreignUuid($table, 'party_id', 'parties')->nullable();
            $table->string('buyer_name', 200)->nullable();
            $table->char('buyer_gstin', 15)->nullable();
            $table->text('buyer_address')->nullable();
            $table->char('supplier_gstin', 15)->nullable();
            $table->char('supplier_state_code', 2);
            $table->char('place_of_supply', 2);
            $table->boolean('inter_state');
            $table->boolean('prices_include_tax');
            TenantSchema::foreignUuid($table, 'price_list_id', 'price_lists')->nullable();
            $table->string('rounding', 4);
            $table->integer('bill_discount_basis_points')->nullable();
            $table->bigInteger('bill_discount_paise');
            $table->bigInteger('gross_paise');
            $table->bigInteger('discount_paise');
            $table->bigInteger('taxable_paise');
            $table->bigInteger('cgst_paise');
            $table->bigInteger('sgst_paise');
            $table->bigInteger('igst_paise');
            $table->bigInteger('cess_paise');
            $table->integer('round_off_paise');
            $table->bigInteger('total_paise');
            $table->smallInteger('line_count');
            $table->uuid('created_by')->nullable();
            TenantSchema::foreignUuid($table, 'device_id', 'devices')->nullable();
            $table->timestampsTz();

            // Rule 46: unique in the financial year, across the company.
            TenantSchema::unique($table, ['company_id', 'financial_year_id', 'number']);
            // A branch's bills, newest first.
            $table->index(['tenant_id', 'branch_id', 'document_date', 'id']);
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('supplier_state_code')->references('code')->on('gst_states')->restrictOnDelete();
            $table->foreign('place_of_supply')->references('code')->on('gst_states')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoices
                ADD CONSTRAINT sales_invoices_rounding_check CHECK (rounding IN ('none', '0.50', '1.00')),
                ADD CONSTRAINT sales_invoices_discount_check CHECK (
                    bill_discount_basis_points IS NULL OR bill_discount_basis_points BETWEEN 0 AND 10000
                ),
                ADD CONSTRAINT sales_invoices_amounts_check CHECK (
                    bill_discount_paise >= 0 AND gross_paise >= 0 AND discount_paise BETWEEN bill_discount_paise AND gross_paise
                    AND taxable_paise >= 0 AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND round_off_paise BETWEEN -50 AND 50 AND total_paise >= 0
                ),
                ADD CONSTRAINT sales_invoices_levy_check CHECK (
                    cgst_paise = sgst_paise AND (inter_state OR igst_paise = 0) AND (NOT inter_state OR cgst_paise = 0)
                ),
                ADD CONSTRAINT sales_invoices_total_check CHECK (
                    total_paise = taxable_paise + cgst_paise + sgst_paise + igst_paise + cess_paise + round_off_paise
                ),
                ADD CONSTRAINT sales_invoices_buyer_check CHECK (buyer_gstin IS NULL OR party_id IS NOT NULL),
                ADD CONSTRAINT sales_invoices_line_count_check CHECK (line_count BETWEEN 1 AND 1000),
                ADD CONSTRAINT sales_invoices_issuer_check CHECK (created_by IS NOT NULL OR device_id IS NOT NULL)
            SQL);

        TenantSchema::create('sales_invoice_lines', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'invoice_id', 'sales_invoices');
            $table->smallInteger('line_no');
            TenantSchema::foreignUuid($table, 'item_id', 'items');
            TenantSchema::foreignUuid($table, 'variant_id', 'item_variants');
            TenantSchema::foreignUuid($table, 'pack_id', 'item_packs')->nullable();
            $table->string('item_name', 300);
            $table->string('hsn_code', 8)->nullable();
            TenantSchema::foreignUuid($table, 'unit_id', 'units');
            $table->string('uqc_code', 3);
            $table->decimal('quantity', 15, 3);
            $table->decimal('factor', 15, 3);
            $table->bigInteger('unit_price_paise');
            $table->bigInteger('mrp_paise')->nullable();
            $table->string('price_source', 30);
            $table->boolean('prices_include_tax');
            TenantSchema::foreignUuid($table, 'tax_rate_id', 'tax_rates');
            TenantSchema::foreignUuid($table, 'tax_rate_version_id', 'tax_rate_versions');
            $table->decimal('tax_rate', 7, 4);
            $table->decimal('cess_rate', 7, 4);
            $table->bigInteger('slab_threshold_paise')->nullable();
            $table->decimal('rate_above', 7, 4)->nullable();
            $table->integer('line_discount_basis_points')->nullable();
            $table->bigInteger('gross_paise');
            $table->bigInteger('line_discount_paise');
            $table->bigInteger('bill_discount_paise');
            $table->bigInteger('taxable_paise');
            $table->bigInteger('cgst_paise');
            $table->bigInteger('sgst_paise');
            $table->bigInteger('igst_paise');
            $table->bigInteger('cess_paise');
            $table->bigInteger('total_paise');
            $table->timestampsTz();

            TenantSchema::unique($table, ['invoice_id', 'line_no']);
            $table->foreign('uqc_code')->references('code')->on('uqc_codes')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoice_lines
                ADD CONSTRAINT sales_invoice_lines_line_no_check CHECK (line_no BETWEEN 1 AND 1000),
                ADD CONSTRAINT sales_invoice_lines_quantity_check CHECK (quantity > 0 AND factor > 0),
                ADD CONSTRAINT sales_invoice_lines_rate_check CHECK (
                    tax_rate >= 0 AND cess_rate >= 0
                    AND (slab_threshold_paise IS NULL) = (rate_above IS NULL)
                ),
                ADD CONSTRAINT sales_invoice_lines_discount_check CHECK (
                    line_discount_basis_points IS NULL OR line_discount_basis_points BETWEEN 0 AND 10000
                ),
                ADD CONSTRAINT sales_invoice_lines_amounts_check CHECK (
                    unit_price_paise >= 0 AND gross_paise >= 0 AND line_discount_paise >= 0 AND bill_discount_paise >= 0
                    AND line_discount_paise + bill_discount_paise <= gross_paise
                    AND taxable_paise >= 0 AND cgst_paise >= 0 AND sgst_paise >= 0 AND igst_paise >= 0 AND cess_paise >= 0
                    AND cgst_paise = sgst_paise AND (cgst_paise = 0 OR igst_paise = 0)
                    AND total_paise = taxable_paise + cgst_paise + sgst_paise + igst_paise + cess_paise
                )
            SQL);

        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE ON public.{$table} FOR EACH ROW EXECUTE PROCEDURE public.reject_voucher_change()");
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            foreach (self::TABLES as $table) {
                DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON public.{$table} FROM {$runtime}");
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Issued invoices are kept; not reversed (expand/contract).');
    }
};
