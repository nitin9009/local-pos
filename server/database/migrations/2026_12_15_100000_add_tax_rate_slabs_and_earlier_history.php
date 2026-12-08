<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Price-dependent GST and a rate's earlier history (ADR 0026 amendment of
 * 8 Dec 2026).
 *
 *  - A version may carry a slab: up to slab_threshold_paise a piece the
 *    version's rate applies, above it rate_above. Both or neither. The
 *    threshold is dated with the version, because it changes too (₹1,000
 *    until 21 Sep 2025, ₹2,500 since).
 *  - tax_rate_versions_not_backdated now also accepts a past-dated version
 *    that is earlier than every version the rate has: it extends the history
 *    backwards. Before a rate's first version nothing resolves, and billing
 *    refuses such a line, so no document can change. A past date between or
 *    after existing versions is still refused, for the owner too. The rate's
 *    row is locked before the earliest date is read, so two such inserts
 *    are taken one after the other.
 *  - tax_rates.name widens from 60 to 100 characters, for names such as
 *    "Apparel and footwear (5% up to ₹2,500 per piece or pair, else 18%)".
 *
 * Expand-only: the previous release reads the new columns as absent, and
 * never inserts an earlier version.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE public.tax_rate_versions
                ADD COLUMN slab_threshold_paise bigint,
                ADD COLUMN rate_above numeric(7, 4),
                ADD CONSTRAINT tax_rate_versions_slab_check CHECK ((slab_threshold_paise IS NULL) = (rate_above IS NULL)),
                ADD CONSTRAINT tax_rate_versions_slab_threshold_check CHECK (slab_threshold_paise > 0),
                ADD CONSTRAINT tax_rate_versions_rate_above_check CHECK (rate_above >= 0 AND rate_above <= 100)
            SQL);

        DB::statement('ALTER TABLE public.tax_rates ALTER COLUMN name TYPE varchar(100)');

        // The message keeps "takes effect today or later": the previous
        // release's TaxRateService recognises the refusal by it.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.reject_backdated_tax_rate_version() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                today date := (pg_catalog.now() AT TIME ZONE 'Asia/Kolkata')::date;
                earliest date;
            BEGIN
                PERFORM 1 FROM public.tax_rates
                    WHERE id = NEW.tax_rate_id AND tenant_id = NEW.tenant_id
                    FOR UPDATE;

                IF NEW.effective_from < today THEN
                    SELECT pg_catalog.min(v.effective_from) INTO earliest
                    FROM public.tax_rate_versions v
                    WHERE v.tenant_id = NEW.tenant_id AND v.tax_rate_id = NEW.tax_rate_id;

                    IF earliest IS NOT NULL AND NEW.effective_from >= earliest THEN
                        RAISE EXCEPTION 'a later version of tax rate % takes effect today or later; a past date must be earlier than its earliest version (%)', NEW.tax_rate_id, earliest
                            USING ERRCODE = 'insufficient_privilege';
                    END IF;
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
    }

    public function down(): void
    {
        throw new LogicException('Expand-only: tax rate versions are kept; not reversed.');
    }
};
