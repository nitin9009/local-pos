<?php

declare(strict_types=1);

namespace App\EInvoicing;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Models\Company;
use App\Models\EinvoiceCoverage;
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
 * (einvoice.threshold_paise), and stays covered:
 *  - each declaration that shows coverage records it (einvoice_coverage);
 *    a recorded date never moves later, even if a declaration is corrected
 *    or the threshold rises;
 *  - the latest declarations are also checked against today's threshold,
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

        foreach (EinvoiceCoverage::query()->whereIn('pan', $pans)->get(['pan', 'covered_from']) as $row) {
            $result[$row->pan] = self::earlier($result[$row->pan] ?? null, $row->covered_from->toDateString());
        }

        return $result;
    }

    /**
     * Every declaration for each PAN and year, oldest first: one query. The
     * last one for a year is in force; the earlier ones are corrections it
     * replaced. Order is by created_at, then by the UUIDv7 id (millisecond
     * time), and declare() serialises declarations for a PAN and year.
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
     * 2024-25), in paise, and the coverage it shows.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function declare(User $actor, Company $company, int $year, int $turnoverPaise): TurnoverDeclaration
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

        return $this->db->connection()->transaction(function () use ($actor, $company, $pan, $year, $turnoverPaise): TurnoverDeclaration {
            // One declaration at a time for a PAN and year, so each replaces the one before it.
            $this->db->connection()->select(
                'SELECT pg_catalog.pg_advisory_xact_lock(?, pg_catalog.hashtext(?))',
                [self::LOCK_CLASS, "{$company->tenant_id}:{$pan}:{$year}"],
            );

            $previous = $this->latestDeclarations([$pan])[$pan][$year] ?? null;

            $declaration = new TurnoverDeclaration(['pan' => $pan, 'financial_year' => $year, 'turnover_paise' => $turnoverPaise]);
            $declaration->declared_by = $actor->id;
            $declaration->save();

            $context = RequestContext::fromRequest(request());
            $this->audit->record('turnover.declared', $declaration,
                $previous === null ? null : ['turnover_paise' => $previous->turnover_paise, 'declaration_id' => $previous->id],
                ['pan' => $pan, 'financial_year' => $year, 'turnover_paise' => $turnoverPaise],
                $context, Actor::user($actor->id));

            $threshold = $this->thresholdPaise();
            $from = self::coveredFromYear($year);

            if ($turnoverPaise > $threshold) {
                $recorded = EinvoiceCoverage::query()->where('pan', $pan)->min('covered_from');

                if (! is_string($recorded) || substr($recorded, 0, 10) > $from) {
                    $coverage = EinvoiceCoverage::query()->create(['pan' => $pan, 'covered_from' => $from, 'turnover_declaration_id' => $declaration->id]);

                    $this->audit->record('einvoice.covered', $coverage, null, [
                        'pan' => $pan,
                        'covered_from' => $from,
                        'financial_year' => $year,
                        'turnover_paise' => $turnoverPaise,
                        'threshold_paise' => $threshold,
                    ], $context, Actor::user($actor->id));
                }
            }

            return $declaration;
        });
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
