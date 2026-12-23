<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The buyer's details on a large bill (ADR 0035 §13, CGST Rule 46(f)): a
 * bill of ₹50,000 or more to a buyer without a GSTIN carries the buyer's
 * name and address (already columns), the delivery address and the state
 * with its code. They are typed on the bill and kept on the invoice only,
 * never as a customer.
 *
 * Expand-only: two nullable columns. The previous release never writes
 * them, and nothing reads them yet but the receipt and the A4 and A5
 * copies of this release.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoices
                ADD COLUMN delivery_address text NULL,
                ADD COLUMN buyer_state_code char(2) NULL,
                ADD CONSTRAINT sales_invoices_buyer_state_code_foreign
                    FOREIGN KEY (buyer_state_code) REFERENCES public.gst_states (code) ON DELETE RESTRICT,
                ADD CONSTRAINT sales_invoices_delivery_address_check CHECK (char_length(delivery_address) BETWEEN 1 AND 500)
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_invoices
                DROP CONSTRAINT IF EXISTS sales_invoices_delivery_address_check,
                DROP CONSTRAINT IF EXISTS sales_invoices_buyer_state_code_foreign,
                DROP COLUMN IF EXISTS buyer_state_code,
                DROP COLUMN IF EXISTS delivery_address
            SQL);
    }
};
