<?php

declare(strict_types=1);

use App\Database\DatabaseRoles;
use App\Database\TenantSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * The books themselves (ADR 0031 §5): vouchers and their lines, written
 * only by App\Accounting\PostingService. The database makes sure that:
 *
 *  - every voucher balances: its lines number line_count, and debits and
 *    credits each total total_paise. A deferred constraint trigger checks
 *    at commit, and fails closed: a voucher whose rows it can't see (no
 *    tenant set) is refused, not passed;
 *  - nothing is posted where the books are shut: the posting date falls in
 *    the voucher's financial year, on or after the day the books begin,
 *    after companies.books_locked_through, in a year that isn't closed;
 *  - a line's account, and the voucher's year, belong to the voucher's
 *    company (composite foreign keys), and a line carries its voucher's
 *    posting date;
 *  - a line on the customers or suppliers account names a party, and no
 *    other line does (ADR 0031 §3: parties are a sub-ledger);
 *  - a voucher is reversed at most once, never by another reversal, and
 *    the same document is posted (or reversed) once: the idempotency key
 *    (company, source type, source ID, action) is unique;
 *  - nothing posted changes or goes: no UPDATE, DELETE or TRUNCATE for the
 *    runtime user, a table-owner trigger refusing UPDATE for everyone, and
 *    guard_delete on both tables (ADR 0021).
 *
 * document_date is the document's own date (GST and tax rates); posting
 * date is the day it entered the books (ledgers and the lock). They differ
 * only when the document's day was locked and it was posted on the first
 * open day instead, which reported_late records.
 *
 * Expand-only: new tables, a new unique index on financial_years, and the
 * document-number type checks widened to admit voucher numbers. The
 * previous release reads none of it.
 */
return new class extends Migration
{
    private const TABLES = ['vouchers', 'voucher_lines'];

    private const NUMBER_TYPES = "'sales_invoice', 'journal_voucher', 'opening_voucher', 'reversal_voucher'";

    public function up(): void
    {
        // A voucher's year must be its company's.
        DB::statement('CREATE UNIQUE INDEX financial_years_tenant_id_company_id_id_unique ON public.financial_years (tenant_id, company_id, id)');

        TenantSchema::create('vouchers', function (Blueprint $table): void {
            TenantSchema::foreignUuid($table, 'company_id', 'companies');
            $table->uuid('financial_year_id');
            $table->string('kind', 20);
            $table->string('number', 16);
            $table->date('document_date');
            $table->date('posting_date');
            $table->boolean('reported_late');
            $table->string('narration', 500)->nullable();
            // The idempotency key: what was posted, and whether this posts or reverses it.
            $table->string('source_type', 30);
            $table->uuid('source_id');
            $table->string('action', 10);
            $table->char('content_hash', 64);
            $table->uuid('reverses_voucher_id')->nullable();
            $table->integer('line_count');
            $table->bigInteger('total_paise');
            $table->uuid('posted_by')->nullable();
            $table->foreign('posted_by')->references('id')->on('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->timestampsTz();

            TenantSchema::unique($table, ['company_id', 'id']);
            // Lines point here, so they carry the voucher's posting date.
            TenantSchema::unique($table, ['company_id', 'id', 'posting_date'], 'vouchers_id_posting_date_unique');
            TenantSchema::unique($table, ['company_id', 'source_type', 'source_id', 'action'], 'vouchers_source_unique');
            TenantSchema::unique($table, ['company_id', 'financial_year_id', 'number'], 'vouchers_number_unique');
            $table->index(['tenant_id', 'company_id', 'posting_date', 'id']);
        });
        DB::statement('CREATE UNIQUE INDEX vouchers_reversed_once ON public.vouchers (tenant_id, reverses_voucher_id) WHERE reverses_voucher_id IS NOT NULL');
        DB::statement(<<<'SQL'
            ALTER TABLE public.vouchers
                ADD CONSTRAINT vouchers_kind_check CHECK (kind IN ('opening', 'journal', 'reversal')),
                ADD CONSTRAINT vouchers_action_check CHECK (action IN ('post', 'reverse')),
                ADD CONSTRAINT vouchers_reversal_check CHECK (
                    (kind = 'reversal') = (action = 'reverse')
                    AND (kind = 'reversal') = (reverses_voucher_id IS NOT NULL)
                    AND (reverses_voucher_id IS NULL OR reverses_voucher_id <> id)
                ),
                ADD CONSTRAINT vouchers_number_check CHECK (number <> ''),
                ADD CONSTRAINT vouchers_dates_check CHECK (
                    posting_date >= document_date AND reported_late = (posting_date > document_date)
                ),
                ADD CONSTRAINT vouchers_content_hash_check CHECK (content_hash ~ '^[0-9a-f]{64}$'),
                ADD CONSTRAINT vouchers_totals_check CHECK (line_count BETWEEN 2 AND 1000 AND total_paise > 0),
                ADD CONSTRAINT vouchers_year_foreign FOREIGN KEY (tenant_id, company_id, financial_year_id)
                    REFERENCES public.financial_years (tenant_id, company_id, id) ON DELETE RESTRICT,
                ADD CONSTRAINT vouchers_reverses_foreign FOREIGN KEY (tenant_id, company_id, reverses_voucher_id)
                    REFERENCES public.vouchers (tenant_id, company_id, id) ON DELETE RESTRICT
            SQL);

        TenantSchema::create('voucher_lines', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('voucher_id');
            $table->smallInteger('line_no');
            $table->date('posting_date');
            $table->uuid('account_id');
            TenantSchema::foreignUuid($table, 'party_id', 'parties')->nullable();
            $table->bigInteger('debit_paise');
            $table->bigInteger('credit_paise');
            // What GSTR-1 and GSTR-3B need, line by line (ADR 0031 §4).
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->string('supply_type', 10)->nullable();
            $table->string('supply_to', 3)->nullable();
            $table->char('place_of_supply', 2)->nullable();
            $table->timestampsTz();

            TenantSchema::unique($table, ['voucher_id', 'line_no']);
            $table->index(['tenant_id', 'company_id', 'account_id', 'posting_date', 'id']);
        });
        // A party's statement reads its lines in date order (ADR 0031 §3).
        DB::statement('CREATE INDEX voucher_lines_party_index ON public.voucher_lines (tenant_id, company_id, party_id, posting_date, id) WHERE party_id IS NOT NULL');
        DB::statement(<<<'SQL'
            ALTER TABLE public.voucher_lines
                ADD CONSTRAINT voucher_lines_amount_check CHECK (
                    (debit_paise > 0 AND credit_paise = 0) OR (credit_paise > 0 AND debit_paise = 0)
                ),
                ADD CONSTRAINT voucher_lines_line_no_check CHECK (line_no BETWEEN 1 AND 1000),
                ADD CONSTRAINT voucher_lines_tax_rate_check CHECK (tax_rate BETWEEN 0 AND 100),
                ADD CONSTRAINT voucher_lines_supply_type_check CHECK (supply_type IN ('taxable', 'exempt', 'nil_rated', 'non_gst')),
                ADD CONSTRAINT voucher_lines_untaxed_check CHECK (
                    supply_type IS NULL OR supply_type = 'taxable' OR tax_rate IS NULL OR tax_rate = 0
                ),
                ADD CONSTRAINT voucher_lines_supply_to_check CHECK (supply_to IN ('b2b', 'b2c')),
                ADD CONSTRAINT voucher_lines_place_of_supply_check CHECK (place_of_supply ~ '^[0-9]{2}$'),
                ADD CONSTRAINT voucher_lines_voucher_foreign FOREIGN KEY (tenant_id, company_id, voucher_id, posting_date)
                    REFERENCES public.vouchers (tenant_id, company_id, id, posting_date) ON DELETE RESTRICT,
                ADD CONSTRAINT voucher_lines_account_foreign FOREIGN KEY (tenant_id, company_id, account_id)
                    REFERENCES public.accounts (tenant_id, company_id, id) ON DELETE RESTRICT
            SQL);

        $this->balanceTriggers();
        $this->periodTrigger();
        $this->partyTrigger();
        $this->immutableTriggers();

        // Voucher numbers come from DocumentNumbering, like invoice numbers.
        foreach (['document_series', 'document_numbers'] as $table) {
            DB::statement("ALTER TABLE public.{$table} DROP CONSTRAINT {$table}_doc_type_check");
            DB::statement("ALTER TABLE public.{$table} ADD CONSTRAINT {$table}_doc_type_check CHECK (doc_type IN (".self::NUMBER_TYPES.'))');
        }

        $runtime = DatabaseRoles::runtime();

        if ($runtime !== null) {
            $tables = implode(', ', array_map(fn (string $name): string => "public.{$name}", self::TABLES));
            DB::statement("REVOKE UPDATE, DELETE, TRUNCATE ON {$tables} FROM {$runtime}");
        }
    }

    public function down(): void
    {
        throw new LogicException('The books are kept; not reversed (expand/contract).');
    }

    /**
     * One function for both tables: a new voucher, or a line added to one,
     * is checked at commit. Invoker's rights, so row-level security applies:
     * with no tenant set, nothing is visible and the voucher is refused.
     */
    private function balanceTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_voucher_balanced() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                target uuid;
                expected_lines integer;
                expected_total bigint;
                found_lines integer;
                debits bigint;
                credits bigint;
            BEGIN
                IF TG_TABLE_NAME = 'vouchers' THEN
                    target := NEW.id;
                ELSE
                    target := NEW.voucher_id;
                END IF;

                SELECT v.line_count, v.total_paise INTO expected_lines, expected_total
                FROM public.vouchers v
                WHERE v.tenant_id = NEW.tenant_id AND v.id = target;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'voucher % can''t be checked: its rows are not visible', target
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT count(*), coalesce(sum(l.debit_paise), 0), coalesce(sum(l.credit_paise), 0)
                    INTO found_lines, debits, credits
                FROM public.voucher_lines l
                WHERE l.tenant_id = NEW.tenant_id AND l.voucher_id = target;

                IF found_lines <> expected_lines OR debits <> expected_total OR credits <> expected_total THEN
                    RAISE EXCEPTION 'voucher % does not balance: % lines, debits %, credits %; expected % lines totalling %',
                        target, found_lines, debits, credits, expected_lines, expected_total
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_voucher_balanced() FROM PUBLIC');

        foreach (self::TABLES as $table) {
            DB::statement("CREATE CONSTRAINT TRIGGER {$table}_balanced AFTER INSERT ON public.{$table} DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE PROCEDURE public.check_voucher_balanced()");
        }
    }

    /**
     * The lock, in the database too: PostingService holds the company row
     * FOR SHARE, so the lock can't move between this check and the commit.
     */
    private function periodTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_voucher_period() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                fy public.financial_years%ROWTYPE;
                locked_through date;
                reversed_kind text;
            BEGIN
                SELECT * INTO fy FROM public.financial_years y
                WHERE y.tenant_id = NEW.tenant_id AND y.company_id = NEW.company_id AND y.id = NEW.financial_year_id;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'the financial year of voucher % is not visible', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;

                SELECT c.books_locked_through INTO locked_through FROM public.companies c
                WHERE c.tenant_id = NEW.tenant_id AND c.id = NEW.company_id;

                IF fy.locked_at IS NOT NULL
                    OR NEW.posting_date < fy.books_begin_on
                    OR NEW.posting_date > fy.ends_on
                    OR NEW.posting_date <= locked_through
                THEN
                    RAISE EXCEPTION 'the books of company % are not open on %', NEW.company_id, NEW.posting_date
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.reverses_voucher_id IS NOT NULL THEN
                    SELECT v.kind INTO reversed_kind FROM public.vouchers v
                    WHERE v.tenant_id = NEW.tenant_id AND v.company_id = NEW.company_id AND v.id = NEW.reverses_voucher_id;

                    IF reversed_kind IS NULL OR reversed_kind = 'reversal' THEN
                        RAISE EXCEPTION 'voucher % can''t be reversed', NEW.reverses_voucher_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_voucher_period() FROM PUBLIC');
        DB::statement('CREATE TRIGGER vouchers_open_period BEFORE INSERT ON public.vouchers FOR EACH ROW EXECUTE PROCEDURE public.check_voucher_period()');
    }

    private function partyTrigger(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.check_voucher_line_party() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            DECLARE
                account_key text;
            BEGIN
                SELECT a.system_key INTO account_key FROM public.accounts a
                WHERE a.tenant_id = NEW.tenant_id AND a.company_id = NEW.company_id AND a.id = NEW.account_id;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'account % is not visible', NEW.account_id
                        USING ERRCODE = 'check_violation';
                END IF;

                IF (coalesce(account_key, '') IN ('customers', 'suppliers')) <> (NEW.party_id IS NOT NULL) THEN
                    RAISE EXCEPTION 'a line names a party exactly when its account is customers or suppliers'
                        USING ERRCODE = 'check_violation';
                END IF;

                RETURN NEW;
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.check_voucher_line_party() FROM PUBLIC');
        DB::statement('CREATE TRIGGER voucher_lines_party BEFORE INSERT ON public.voucher_lines FOR EACH ROW EXECUTE PROCEDURE public.check_voucher_line_party()');
    }

    /** Posted means posted: a mistake is reversed, never edited. */
    private function immutableTriggers(): void
    {
        DB::statement(<<<'SQL'
            CREATE FUNCTION public.reject_voucher_change() RETURNS trigger
                LANGUAGE plpgsql
                SECURITY INVOKER
                SET search_path = pg_catalog
            AS $$
            BEGIN
                RAISE EXCEPTION 'posted vouchers never change: % on %.% is not allowed; reverse the voucher instead', TG_OP, TG_TABLE_SCHEMA, TG_TABLE_NAME
                    USING ERRCODE = 'insufficient_privilege';
            END
            $$
            SQL);
        DB::statement('REVOKE ALL ON FUNCTION public.reject_voucher_change() FROM PUBLIC');

        foreach (self::TABLES as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE ON public.{$table} FOR EACH ROW EXECUTE PROCEDURE public.reject_voucher_change()");
        }
    }
};
