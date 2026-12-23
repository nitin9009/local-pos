<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A credit note awaits the buyer's reversal of input tax credit only when
 * it carries tax (ADR 0041, amended 23 Dec 2026): a registered buyer's
 * note for exempt, nil-rated or non-GST goods has no credit to reverse.
 *
 * Expand-only. The check said the flag is exactly "GST reduced and the
 * buyer has a GSTIN". It now says the flag implies that, and that a note
 * which also carries tax has the flag. The previous release, which sets
 * the flag for every GST note to a registered buyer, still passes; so
 * does every stored row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_notes
                DROP CONSTRAINT sales_credit_notes_gst_check,
                ADD CONSTRAINT sales_credit_notes_gst_check CHECK (
                    (gst_reduced OR (cgst_paise = 0 AND sgst_paise = 0 AND igst_paise = 0 AND cess_paise = 0))
                    AND (NOT (gst_reduced AND after_cutoff))
                    AND (NOT awaits_recipient_reversal OR (gst_reduced AND buyer_gstin IS NOT NULL))
                    AND (awaits_recipient_reversal OR NOT (
                        gst_reduced AND buyer_gstin IS NOT NULL
                        AND cgst_paise + sgst_paise + igst_paise + cess_paise > 0
                    ))
                )
            SQL);
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.sales_credit_notes
                DROP CONSTRAINT sales_credit_notes_gst_check,
                ADD CONSTRAINT sales_credit_notes_gst_check CHECK (
                    (gst_reduced OR (cgst_paise = 0 AND sgst_paise = 0 AND igst_paise = 0 AND cess_paise = 0))
                    AND (NOT (gst_reduced AND after_cutoff))
                    AND (awaits_recipient_reversal = (gst_reduced AND buyer_gstin IS NOT NULL))
                )
            SQL);
    }
};
