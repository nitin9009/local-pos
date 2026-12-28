<?php

declare(strict_types=1);

namespace App\EInvoicing;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Models\Company;
use App\Models\EinvoiceCoverage;
use App\Models\EinvoiceCoverageWithdrawal;
use App\Models\TurnoverDeclaration;
use App\Models\User;
use App\Settings\Settings;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Whether a company must e-invoice (ADR 0026 §6). No GSP here: that is
 * Phase 5. E-invoicing is decided for the PAN (in the company's GSTIN),
 * across all its GSTINs, so its aggregate turnover has to be declared: our
 * books see only this business's registrations.
 *
 * A PAN is covered from 1 April after the first financial year, from
 * 2017-18, whose declared turnover exceeds the platform threshold
 * (einvoice.threshold_paise):
 *  - the declaration in force for a year is the latest; a correction needs
 *    a reason;
 *  - each declaration records the coverage the declarations in force show
 *    (einvoice_coverage), with the threshold it was recorded under, so a
 *    rise in the threshold never withdraws it;
 *  - until the business issues a document under it, coverage is
 *    provisional: a correction that leaves it unsupported withdraws it
 *    (einvoice_coverage_withdrawals). From the first such document it is
 *    permanent (enforced by the first invoice PR: see isFinal());
 *  - the declarations in force are also checked against today's threshold,
 *    so a lower threshold covers a PAN without waiting for a declaration.
 * Dates before 1 Aug 2023 (when the ₹5 crore limit began) are not
 * meaningful: only current documents ask.
 */
final readonly class EInvoicing
{
    public const FIRST_YEAR = 2017;

    /** ₹90 lakh crore: far above any real turnover, inside bigint. */
    public const MAX_PAISE = 9_000_000_000_000_000;

    /** Advisory lock class for declarations (the audit chain uses 7213). */
    private const LOCK_CLASS = 7214;

    public function __construct(
        private Settings $settings,
        private Gate $gate,
        private PermissionCatalogue $permissions,
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /** The PAN in the company's GSTIN, or null without one. */
    public static function panOf(Company $company): ?string
    {
        $gstin = $company->gstin;

        return is_string($gstin) && strlen($gstin) === 15 ? substr($gstin, 2, 10) : null;
    }

    /** The financial year a calendar date in India falls in: 2024 for 2024-25. */
    public static function financialYearOf(CarbonInterface|string $date): int
    {
        $day = CarbonImmutable::parse(TaxRates::day($date));

        return $day->month >= 4 ? $day->year : $day->year - 1;
    }

    public static function currentFinancialYear(): int
    {
        return self::financialYearOf(TaxRates::today());
    }

    /** "2024-25" */
    public static function yearLabel(int $year): string
    {
        return sprintf('%d-%02d', $year, ($year + 1) % 100);
    }

    public function thresholdPaise(): int
    {
        return (int) $this->settings->get('einvoice.threshold_paise');
    }

    /**
     * When each PAN is covered from (Y-m-d), or null. Two queries.
     *
     * @param  list<string>  $pans
     * @param  array<string, array<int, TurnoverDeclaration>>|null  $latest  from latestDeclarations(), if already loaded
     * @return array<string, string|null>
     */
    public function coverage(array $pans, ?array $latest = null): array
    {
        $pans = array_values(array_unique($pans));
        $result = array_fill_keys($pans, null);

        if ($pans === []) {
            return $result;
        }

        $threshold = $this->thresholdPaise();

        foreach ($latest ?? $this->latestDeclarations($pans) as $pan => $years) {
            foreach ($years as $year => $declaration) {
                if ($declaration->turnover_paise > $threshold) {
                    $result[$pan] = self::earlier($result[$pan], self::coveredFromYear($year));
                }
            }
        }

        foreach (EinvoiceCoverage::query()->whereIn('pan', $pans)->whereDoesntHave('withdrawal')->get(['pan', 'covered_from']) as $row) {
            $result[$row->pan] = self::earlier($result[$row->pan] ?? null, $row->covered_from->toDateString());
        }

        return $result;
    }

    /**
     * Every declaration for each PAN and year, oldest first: one query. The
     * last one for a year is in force; the earlier ones are corrections it
     * replaced. Order is by created_at, then by the UUIDv7 id (millisecond
     * time), and declare() serialises declarations for a PAN.
     *
     * @param  list<string>  $pans
     * @return array<string, array<int, non-empty-list<TurnoverDeclaration>>>
     */
    public function declarationHistory(array $pans): array
    {
        $history = [];

        if ($pans === []) {
            return $history;
        }

        $rows = TurnoverDeclaration::query()
            ->whereIn('pan', $pans)
            ->with('declarer:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($rows as $declaration) {
            $history[$declaration->pan][$declaration->financial_year][] = $declaration;
        }

        foreach ($history as &$years) {
            ksort($years);
        }

        return $history;
    }

    /**
     * The declaration in force for each PAN and year: the latest.
     *
     * @param  list<string>  $pans
     * @param  array<string, array<int, non-empty-list<TurnoverDeclaration>>>|null  $history  from declarationHistory(), if already loaded
     * @return array<string, array<int, TurnoverDeclaration>>
     */
    public function latestDeclarations(array $pans, ?array $history = null): array
    {
        return array_map(
            fn (array $years): array => array_map(fn (array $declarations): TurnoverDeclaration => $declarations[array_key_last($declarations)], $years),
            $history ?? $this->declarationHistory($pans),
        );
    }

    /**
     * The aggregate turnover HSN codes go by on a document of $date
     * (App\Sales\HsnRule): the declaration in force for the latest year
     * declared before the document's financial year, or null with none (or
     * no GSTIN). One query.
     */
    public function turnoverBefore(Company $company, CarbonInterface|string $date): ?int
    {
        $pan = self::panOf($company);

        if ($pan === null) {
            return null;
        }

        $turnover = TurnoverDeclaration::query()
            ->where('pan', $pan)
            ->where('financial_year', '<', self::financialYearOf($date))
            ->orderByDesc('financial_year')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('turnover_paise');

        return $turnover === null ? null : (int) $turnover;
    }

    /**
     * The turnover HSN codes go by in $financialYear, as turnoverBefore()
     * reads it, from one PAN's latestDeclarations(): the latest year declared
     * before it, or null with none. No query.
     *
     * @param  array<int, TurnoverDeclaration>  $years
     */
    public static function turnoverForYear(array $years, int $financialYear): ?int
    {
        $before = array_filter(array_keys($years), fn (int $year): bool => $year < $financialYear);

        return $before === [] ? null : (int) $years[max($before)]->turnover_paise;
    }

    /** Whether the company's PAN has any turnover declared. One query. */
    public function hasDeclaration(Company $company): bool
    {
        $pan = self::panOf($company);

        return $pan !== null && TurnoverDeclaration::query()->where('pan', $pan)->exists();
    }

    public function applies(Company $company, CarbonInterface|string $date): bool
    {
        $pan = self::panOf($company);

        if ($pan === null) {
            return false;
        }

        $from = $this->coverage([$pan])[$pan];

        return $from !== null && $from <= TaxRates::day($date);
    }

    /**
     * Records $company's PAN's aggregate turnover for $year (2024 for
     * 2024-25), in paise, and brings the PAN's coverage in line with it.
     * A correction (a second declaration for the same year) needs a reason.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function declare(User $actor, Company $company, int $year, int $turnoverPaise, ?string $reason = null): TurnoverDeclaration
    {
        if (! $this->gate->forUser($actor)->allows('taxes.manage', [$company])) {
            throw new AuthorizationException((string) __('You need the permission “:permission” for this company to declare its turnover.', [
                'permission' => __($this->permissions->tenantPermissions()['taxes.manage'] ?? 'taxes.manage'),
            ]));
        }

        $pan = self::panOf($company)
            ?? throw new InvalidArgumentException((string) __('Add the company’s GSTIN first: e-invoicing is decided for the PAN in it.'));

        if ($year < self::FIRST_YEAR || $year > self::currentFinancialYear()) {
            throw new InvalidArgumentException((string) __('Choose a financial year from 2017-18 to this one.'));
        }

        if ($turnoverPaise < 0 || $turnoverPaise > self::MAX_PAISE) {
            throw new InvalidArgumentException((string) __('Enter the turnover in whole rupees.'));
        }

        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason ?? ''));

        if (mb_strlen($reason) > 500) {
            throw new DeclarationRefused((string) __('Keep the reason to 500 characters.'), 'reason');
        }

        return $this->db->connection()->transaction(function () use ($actor, $company, $pan, $year, $turnoverPaise, $reason): TurnoverDeclaration {
            // One declaration at a time for a PAN: each replaces the one before
            // it for its year, and coverage is reconciled across all its years.
            $this->db->connection()->select(
                'SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))',
                [self::LOCK_CLASS, "{$company->tenant_id}:{$pan}"],
            );

            $previous = $this->latestDeclarations([$pan])[$pan][$year] ?? null;

            if ($previous !== null && $reason === '') {
                throw new DeclarationRefused((string) __('Give a reason for the correction: it replaces the turnover already declared for :year.', [
                    'year' => self::yearLabel($year),
                ]), 'reason');
            }

            $declaration = new TurnoverDeclaration([
                'pan' => $pan,
                'financial_year' => $year,
                'turnover_paise' => $turnoverPaise,
                'reason' => $reason === '' ? null : $reason,
            ]);
            $declaration->declared_by = $actor->id;
            $declaration->save();

            $context = RequestContext::fromRequest(request());
            $this->audit->record('turnover.declared', $declaration,
                $previous === null ? null : ['turnover_paise' => $previous->turnover_paise, 'declaration_id' => $previous->id],
                ['pan' => $pan, 'financial_year' => $year, 'turnover_paise' => $turnoverPaise, 'reason' => $declaration->reason],
                $context, Actor::user($actor->id));

            $this->reconcile($actor, $pan, $declaration, $context);

            return $declaration;
        });
    }

    /**
     * After $declaration, brings the PAN's recorded coverage in line with
     * the declarations in force:
     *  1. coverage recorded from $declaration's year that the year's
     *     declaration in force no longer supports (it no longer exceeds the
     *     threshold the coverage was recorded under) is withdrawn, with the
     *     correction's reason; it is never changed or deleted. Coverage that
     *     is final stays, and the correction is audited against it;
     *  2. if the declarations in force show coverage earlier than any still
     *     recorded, that coverage is recorded.
     *
     * @param  array<string, string>|null  $context  the request's, from RequestContext
     */
    private function reconcile(User $actor, string $pan, TurnoverDeclaration $declaration, ?array $context): void
    {
        $latest = $this->latestDeclarations([$pan])[$pan] ?? [];
        $threshold = $this->thresholdPaise();
        $year = $declaration->financial_year;

        $active = EinvoiceCoverage::query()
            ->where('pan', $pan)
            ->whereDoesntHave('withdrawal')
            ->with('declaration')
            ->orderBy('covered_from')
            ->get();

        $recorded = null;

        foreach ($active as $coverage) {
            $inForce = $latest[$coverage->declaration->financial_year] ?? null;
            $limit = $coverage->threshold_paise;
            $supported = $inForce !== null && $inForce->turnover_paise > $limit;

            if ($supported || $coverage->declaration->financial_year !== $year) {
                $recorded = self::earlier($recorded, $coverage->covered_from->toDateString());

                continue;
            }

            if ($this->isFinal($coverage)) {
                // Final: the correction stands (declared turnover must stay
                // accurate for audits and the annual return), and so does the coverage.
                $recorded = self::earlier($recorded, $coverage->covered_from->toDateString());

                $this->audit->record('einvoice.correction_after_final', $coverage,
                    [
                        'covered_from' => $coverage->covered_from->toDateString(),
                        'declaration_id' => $coverage->turnover_declaration_id,
                        'turnover_paise' => $coverage->declaration->turnover_paise,
                        'threshold_paise' => $limit,
                    ],
                    [
                        'pan' => $pan,
                        'financial_year' => $year,
                        'declaration_id' => $declaration->id,
                        'turnover_paise' => $declaration->turnover_paise,
                        'reason' => $declaration->reason,
                    ],
                    $context, Actor::user($actor->id));

                continue;
            }

            $withdrawal = new EinvoiceCoverageWithdrawal([
                'einvoice_coverage_id' => $coverage->id,
                'turnover_declaration_id' => $declaration->id,
                'reason' => (string) $declaration->reason,
            ]);
            $withdrawal->withdrawn_by = $actor->id;
            $withdrawal->save();

            $this->audit->record('einvoice.coverage_withdrawn', $withdrawal,
                [
                    'covered_from' => $coverage->covered_from->toDateString(),
                    'coverage_id' => $coverage->id,
                    'declaration_id' => $coverage->turnover_declaration_id,
                    'turnover_paise' => $coverage->declaration->turnover_paise,
                    'threshold_paise' => $limit,
                ],
                [
                    'pan' => $pan,
                    'financial_year' => $year,
                    'declaration_id' => $declaration->id,
                    'turnover_paise' => $declaration->turnover_paise,
                    'reason' => $declaration->reason,
                ],
                $context, Actor::user($actor->id));
        }

        // The earliest coverage the declarations in force show today.
        $source = null;
        foreach ($latest as $inForce) {
            if ($inForce->turnover_paise > $threshold
                && ($source === null || $inForce->financial_year < $source->financial_year)) {
                $source = $inForce;
            }
        }

        if ($source === null) {
            return;
        }

        $from = self::coveredFromYear($source->financial_year);

        if ($recorded !== null && $recorded <= $from) {
            return;
        }

        $coverage = EinvoiceCoverage::query()->create([
            'pan' => $pan,
            'covered_from' => $from,
            'turnover_declaration_id' => $source->id,
            'threshold_paise' => $threshold,
        ]);

        $this->audit->record('einvoice.covered', $coverage, null, [
            'pan' => $pan,
            'covered_from' => $from,
            'financial_year' => $source->financial_year,
            'declaration_id' => $source->id,
            'turnover_paise' => $source->turnover_paise,
            'threshold_paise' => $threshold,
        ], $context, Actor::user($actor->id));
    }

    /**
     * The years whose declaration in force no longer supports the coverage
     * they recorded, where that coverage stays because it is final:
     * [pan => [year => covered_from]]. Two queries.
     *
     * @param  list<string>  $pans
     * @param  array<string, array<int, TurnoverDeclaration>>  $latest  from latestDeclarations()
     * @return array<string, array<int, string>>
     */
    public function coverageHeld(array $pans, array $latest): array
    {
        $held = [];

        if ($pans === []) {
            return $held;
        }

        $rows = EinvoiceCoverage::query()
            ->whereIn('pan', $pans)
            ->whereDoesntHave('withdrawal')
            ->with('declaration:id,financial_year')
            ->get();

        foreach ($rows as $coverage) {
            $year = $coverage->declaration->financial_year;
            $inForce = $latest[$coverage->pan][$year] ?? null;

            if ($inForce !== null && $inForce->turnover_paise <= $coverage->threshold_paise && $this->isFinal($coverage)) {
                $held[$coverage->pan][$year] = $coverage->covered_from->toDateString();
            }
        }

        return $held;
    }

    /**
     * Whether coverage is final: once the business has issued a document
     * dated on or after it starts, it can never be withdrawn. A correction
     * after that is still saved, and audited as einvoice.correction_after_final.
     */
    private function isFinal(EinvoiceCoverage $coverage): bool
    {
        // TODO(first invoice PR): return true once the business has issued a
        // document dated on or after $coverage->covered_from (ADR 0026
        // amendment). No documents exist yet, so coverage is still provisional.
        return false;
    }

    /** 1 April after the year: 2024-25 exceeding means covered from 1 Apr 2025. */
    public static function coveredFromYear(int $year): string
    {
        return sprintf('%d-04-01', $year + 1);
    }

    private static function earlier(?string $a, string $b): string
    {
        return $a === null || $b < $a ? $b : $a;
    }
}
