<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\User;
use App\Notices\Notices;
use App\Settings\SeriesFormat;
use App\Support\FieldErrors;
use App\Support\Refusals;
use App\Tax\TaxRates;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * When a company's books begin, the financial years they run over, and how
 * far they are locked (ADR 0031). Dates are calendar dates in India.
 *
 *  - Years are opened from the one the books begin in to the current one:
 *    when a company is added, on every deploy, and by a daily job, so 1
 *    April opens a new one. The next year can be opened early.
 *  - Nothing may be posted on or before companies.books_locked_through.
 *    Only an Admin locks or unlocks (PermissionCatalogue::isAdminOnly);
 *    unlocking needs a reason and tells the owner.
 *  - The day a year's annual return was filed may be recorded: it can end
 *    the time a credit note reduces GST (CGST s.34(2), ADR 0041 §4).
 *
 * Every change is audited, with the company's row locked.
 */
final readonly class FinancialYears
{
    /** Books can't begin before GST did. */
    public const EARLIEST = '2017-04-01';

    public function __construct(
        private AccountingAccess $access,
        private AuditLogger $audit,
        private Notices $notices,
        private DatabaseManager $db,
    ) {}

    /**
     * Opens every year the company should have and doesn't. A company with
     * none begins its books on $beginOn, or 1 April of the current year.
     *
     * @return int years opened
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public function ensureOpen(Company $company, ?Actor $actor = null, ?string $beginOn = null): int
    {
        return $this->db->connection()->transaction(function () use ($company, $actor, $beginOn): int {
            $this->lockRow($company);
            $years = $this->years($company);
            $current = self::currentStartYear();
            $begin = null;

            if ($years->isEmpty()) {
                $begin = $this->validBegin($beginOn ?? FinancialYear::spanStarting($current)['starts_on']);
                $from = self::startYear($begin);
            } else {
                $from = $years->last()->starts_on->year + 1;
            }

            for ($year = $from; $year <= $current; $year++) {
                $this->open($company, $year, $actor ?? Actor::system(), $year === $from ? $begin : null);
            }

            return max(0, $current - $from + 1);
        });
    }

    /**
     * Moves the day the books begin. The years from it to the latest are
     * open; any before it are closed, since nothing may be posted in them.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function changeBegin(User $actor, Company $company, string $date): void
    {
        $this->access->assertCan($actor, 'financial_years.manage', $company);
        $date = $this->validBegin($date);

        $this->db->connection()->transaction(function () use ($actor, $company, $date): void {
            $locked = $this->lockRow($company);
            $years = $this->years($company)->keyBy(fn (FinancialYear $year): int => $year->starts_on->year);
            $old = $this->beginOf($years);

            if ($old === $date) {
                return;
            }

            if ($locked->books_locked_through !== null) {
                throw FieldErrors::of('books_begin_on', (string) __('Unlock the books first: the day they begin can’t change while they are locked.'));
            }

            // Fixed from the first posting: opening balances are dated on it.
            if (PostingService::hasPostings($locked)) {
                throw FieldErrors::of('books_begin_on', (string) __('Something has been posted, so the day the books begin can’t change any more.'));
            }

            $from = self::startYear($date);
            $by = Actor::user($actor->id);

            for ($year = $from; $year <= max(self::currentStartYear(), (int) $years->keys()->max()); $year++) {
                $found = $years->get($year);

                if (! $found instanceof FinancialYear) {
                    $this->open($company, $year, $by, $year === $from ? $date : null);

                    continue;
                }

                $found->forceFill([
                    'books_begin_on' => $year === $from ? $date : $found->starts_on,
                    'locked_at' => null,
                ])->save();
            }

            foreach ($years as $start => $year) {
                if ($start < $from && ! $year->isLocked()) {
                    $year->forceFill(['locked_at' => now()])->save();
                }
            }

            $this->audit->record('books.begin_changed', $company, ['books_begin_on' => $old], ['books_begin_on' => $date], RequestContext::fromRequest(request()), $by);
        });
    }

    /**
     * Opens the year after the latest, ahead of time: one ahead at most.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function openNext(User $actor, Company $company): FinancialYear
    {
        $this->access->assertCan($actor, 'financial_years.manage', $company);

        return $this->db->connection()->transaction(function () use ($actor, $company): FinancialYear {
            $this->lockRow($company);
            $next = $this->nextYear($this->years($company));

            if ($next === null) {
                throw new InvalidArgumentException((string) __('The next financial year is already open.'));
            }

            return $this->open($company, $next, Actor::user($actor->id), null);
        });
    }

    /**
     * Nothing may be posted on or before $through any more.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function lock(User $actor, Company $company, string $through): void
    {
        $this->access->assertCan($actor, 'financial_years.lock', $company);

        $this->db->connection()->transaction(function () use ($actor, $company, $through): void {
            $locked = $this->lockRow($company);
            $date = $this->validDay($through, 'locked_through');
            $begin = $this->beginOf($this->years($company));
            $current = $locked->books_locked_through?->toDateString();

            if ($date >= TaxRates::today()->toDateString()) {
                throw FieldErrors::of('locked_through', (string) __('Choose a day before today: today’s bills still have to be posted.'));
            }

            if ($begin === null || $date < $begin) {
                throw FieldErrors::of('locked_through', (string) __('Choose a day on or after the day the books begin.'));
            }

            if ($current !== null && $date <= $current) {
                throw FieldErrors::of('locked_through', (string) __('The books are already locked up to that day. To go back, unlock them.'));
            }

            $locked->forceFill(['books_locked_through' => $date])->save();
            $this->audit->record('books.locked', $company, ['books_locked_through' => $current], ['books_locked_through' => $date], RequestContext::fromRequest(request()), Actor::user($actor->id));
        });
    }

    /**
     * Unlocks the books back to $through, or altogether. The owner is told.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function unlock(User $actor, Company $company, ?string $through, string $reason): void
    {
        $this->access->assertCan($actor, 'financial_years.lock', $company);

        $this->db->connection()->transaction(function () use ($actor, $company, $through, $reason): void {
            $locked = $this->lockRow($company);
            $current = $locked->books_locked_through?->toDateString();

            if ($current === null) {
                throw new InvalidArgumentException((string) __('The books are not locked.'));
            }

            $reason = trim($reason);
            $refusals = new Refusals;
            $date = $through === null || trim($through) === '' ? null : $refusals->check('unlocked_to', fn (): string => $this->validDay($through, 'unlocked_to'));

            if ($date !== null && ($date >= $current || $date < $this->beginOf($this->years($company)))) {
                $refusals->add('unlocked_to', (string) __('Choose an earlier day, or leave it empty to unlock the books altogether.'));
            }

            if ($reason === '' || mb_strlen($reason) > 500) {
                $refusals->add('reason', (string) __('Say why, in up to 500 characters.'));
            }

            $refusals->throwIfAny();

            $locked->forceFill(['books_locked_through' => $date])->save();
            $this->audit->record(
                'books.unlocked',
                $company,
                ['books_locked_through' => $current],
                ['books_locked_through' => $date, 'reason' => $reason],
                RequestContext::fromRequest(request()),
                Actor::user($actor->id),
            );
            $this->notices->toOwner(Notices::BOOKS_UNLOCKED, [
                'name' => $actor->name,
                'company' => $company->name,
                'from' => $current,
                'to' => $date,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * Records the day a year's annual return was filed (ADR 0041 §4): from
     * then, a credit note against that year's invoices can't reduce GST
     * (CGST s.34(2): 30 November after the year, or the annual return's
     * date if earlier). Null clears it. Never before the year ends, nor
     * after today. Each credit note keeps what it was decided as, so a
     * correction changes only notes issued later. Audited.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function recordAnnualReturn(User $actor, Company $company, string $yearId, ?string $filedOn): void
    {
        $this->access->assertCan($actor, 'financial_years.manage', $company);

        $this->db->connection()->transaction(function () use ($actor, $company, $yearId, $filedOn): void {
            $this->lockRow($company);
            $year = FinancialYear::query()->where('company_id', $company->id)->whereKey($yearId)->lockForUpdate()->first()
                ?? throw FieldErrors::of('financial_year_id', (string) __('Choose a financial year of this company.'));
            $date = $filedOn === null || trim($filedOn) === '' ? null : $this->validDay($filedOn, 'annual_return_filed_on');
            $old = $year->annual_return_filed_on?->toDateString();

            if ($date !== null && $date <= $year->ends_on->toDateString()) {
                throw FieldErrors::of('annual_return_filed_on', (string) __('An annual return is filed after its year ends. Choose a later day.'));
            }

            if ($date !== null && $date > TaxRates::today()->toDateString()) {
                throw FieldErrors::of('annual_return_filed_on', (string) __('Choose the day it was filed: today or earlier.'));
            }

            if ($old === $date) {
                return;
            }

            $year->forceFill(['annual_return_filed_on' => $date])->save();
            $this->audit->record('books.annual_return_recorded', $year, ['annual_return_filed_on' => $old], ['annual_return_filed_on' => $date], RequestContext::fromRequest(request()), Actor::user($actor->id));
        });
    }

    /**
     * A company's years, the oldest first.
     *
     * @return Collection<int, FinancialYear>
     */
    public function years(Company $company): Collection
    {
        return FinancialYear::query()->where('company_id', $company->id)->orderBy('starts_on')->get();
    }

    /**
     * The day the books begin, or null before any year is open.
     *
     * @param  Collection<int, FinancialYear>  $years
     */
    public function beginOf(Collection $years): ?string
    {
        $begin = null;

        foreach ($years as $year) {
            $day = $year->books_begin_on->toDateString();

            if (! $year->isLocked() && ($begin === null || $day < $begin)) {
                $begin = $day;
            }
        }

        return $begin;
    }

    /**
     * The year openNext() would open, or null when it is open already.
     *
     * @param  Collection<int, FinancialYear>  $years
     */
    public function nextYear(Collection $years): ?int
    {
        $latest = $years->max(fn (FinancialYear $year): int => $year->starts_on->year);

        return $latest === null || $latest > self::currentStartYear() ? null : (int) $latest + 1;
    }

    /** 2026 for 2026-27, the financial year today falls in. */
    public static function currentStartYear(): int
    {
        return SeriesFormat::yearOf(TaxRates::today());
    }

    private static function startYear(string $day): int
    {
        return SeriesFormat::yearOf(CarbonImmutable::parse($day, TaxRates::TIMEZONE));
    }

    private function open(Company $company, int $startYear, Actor $actor, ?string $beginOn): FinancialYear
    {
        $span = FinancialYear::spanStarting($startYear);
        $values = [...$span, 'books_begin_on' => $beginOn ?? $span['starts_on']];
        $year = new FinancialYear(['company_id' => $company->id, ...$values]);
        $year->save();

        $this->audit->record('financial_year.opened', $year, null, ['company_id' => $company->id, ...$values], RequestContext::fromRequest(request()), $actor);

        return $year;
    }

    /** Taken before any change, so two never cross. */
    private function lockRow(Company $company): Company
    {
        return Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
    }

    private function validBegin(string $date): string
    {
        $day = $this->validDay($date, 'books_begin_on');

        if ($day < self::EARLIEST || $day > FinancialYear::spanStarting(self::currentStartYear())['ends_on']) {
            throw FieldErrors::of('books_begin_on', (string) __('Choose a day from 1 April 2017 to the end of this financial year.'));
        }

        return $day;
    }

    private function validDay(string $date, string $field): string
    {
        try {
            return TaxRates::day(trim($date));
        } catch (InvalidArgumentException) {
            throw FieldErrors::of($field, (string) __('Choose a date.'));
        }
    }
}
