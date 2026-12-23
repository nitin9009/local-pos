<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountingAccess;
use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Http\Controllers\Concerns\AttemptsChanges;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\User;
use App\Sales\CreditNoteCutoff;
use App\Tax\TaxRates;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounts → Financial years (ADR 0031), one company at a time: the day
 * its books begin, its years, how far they are locked, and when each
 * year's annual return was filed (ADR 0041 §4). The page needs
 * accounts.view at the company; FinancialYears checks each change.
 */
final class FinancialYearsController extends Controller
{
    use AttemptsChanges;

    public function __construct(
        private readonly FinancialYears $years,
        private readonly AccountingAccess $access,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $input = $request->validate(['company' => ['nullable', 'uuid']]);
        $companies = $this->access->companies($user);
        $company = $this->access->pick($companies, isset($input['company']) ? (string) $input['company'] : null);

        return Inertia::render('accounting/financial-years', [
            'companies' => array_map(fn (Company $one): array => ['id' => $one->id, 'name' => $one->name], $companies),
            'books' => $company === null ? null : $this->books($user, $company),
        ]);
    }

    public function open(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $company = $this->company($request);

        return $this->attempt(fn () => $this->years->openNext($user, $company), __('Financial year opened.'));
    }

    public function changeBegin(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $company = $this->company($request);
        $input = $request->validate(['books_begin_on' => ['required', 'string', 'max:10']]);

        return $this->attempt(fn () => $this->years->changeBegin($user, $company, (string) $input['books_begin_on']), __('Saved. The books begin on that day.'));
    }

    public function annualReturn(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $company = $this->company($request);
        $input = $request->validate([
            'financial_year_id' => ['required', 'uuid'],
            'annual_return_filed_on' => ['nullable', 'string', 'max:10'],
        ]);
        $filedOn = isset($input['annual_return_filed_on']) ? (string) $input['annual_return_filed_on'] : null;

        return $this->attempt(
            fn () => $this->years->recordAnnualReturn($user, $company, (string) $input['financial_year_id'], $filedOn),
            $filedOn === null ? __('Saved. No annual return is recorded for that year.') : __('Saved. Credit notes against that year’s bills reduce GST only up to that day.'),
        );
    }

    public function lock(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $company = $this->company($request);
        $input = $request->validate(['locked_through' => ['required', 'string', 'max:10']]);

        return $this->attempt(fn () => $this->years->lock($user, $company, (string) $input['locked_through']), __('Books locked.'));
    }

    public function unlock(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $company = $this->company($request);
        $input = $request->validate([
            'unlocked_to' => ['nullable', 'string', 'max:10'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return $this->attempt(
            fn () => $this->years->unlock($user, $company, isset($input['unlocked_to']) ? (string) $input['unlocked_to'] : null, (string) $input['reason']),
            __('Books unlocked. The owner has been told.'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function books(User $user, Company $company): array
    {
        $years = $this->years->years($company);
        $today = TaxRates::today();

        return [
            'company_id' => $company->id,
            'begin_on' => $this->years->beginOf($years),
            'locked_through' => $company->books_locked_through?->toDateString(),
            // Years the books now begin after are left out.
            'years' => $years->reject(fn (FinancialYear $year): bool => $year->isLocked())->map(fn (FinancialYear $year): array => [
                'id' => $year->id,
                'label' => self::label($year->starts_on->year),
                'starts_on' => $year->starts_on->toDateString(),
                'ends_on' => $year->ends_on->toDateString(),
                'current' => $today->toDateString() >= $year->starts_on->toDateString() && $today->toDateString() <= $year->ends_on->toDateString(),
                // CGST s.34(2): the day its annual return was filed, once it has ended (ADR 0041 §4).
                'ended' => $today->toDateString() > $year->ends_on->toDateString(),
                'annual_return_filed_on' => $year->annual_return_filed_on?->toDateString(),
                'credit_notes_until' => CreditNoteCutoff::lastDay($year->ends_on->toDateString(), $year->annual_return_filed_on?->toDateString()),
            ])->values()->all(),
            'next' => self::label($this->years->nextYear($years)),
            'earliest' => FinancialYears::EARLIEST,
            'latest' => FinancialYear::spanStarting(FinancialYears::currentStartYear())['ends_on'],
            'today' => $today->toDateString(),
            'yesterday' => $today->subDay()->toDateString(),
            'last_month_end' => $today->startOfMonth()->subDay()->toDateString(),
            // The day the books begin is fixed from the first posting.
            'has_postings' => PostingService::hasPostings($company),
            'canManage' => $this->access->can($user, 'financial_years.manage', $company),
            'canLock' => $this->access->can($user, 'financial_years.lock', $company),
        ];
    }

    private static function label(?int $startYear): ?string
    {
        return $startYear === null ? null : sprintf('%d-%02d', $startYear, ($startYear + 1) % 100);
    }

    private function company(Request $request): Company
    {
        $input = $request->validate(['company_id' => ['required', 'uuid']]);

        return Company::query()->findOrFail((string) $input['company_id']);
    }

    /**
     * @param  Closure(): mixed  $change
     */
    private function attempt(Closure $change, string $done): RedirectResponse
    {
        return $this->attemptChange($change, $done, 'financial_years');
    }
}
