<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\Ledgers;
use App\Models\Account;
use App\Models\Company;
use App\Models\CompanyDirector;
use App\Models\ShiftCashMove;
use App\Models\Voucher;
use App\Models\VoucherFlag;
use App\Models\VoucherLine;
use App\Settings\Settings;
use App\Support\Rupees;
use App\Tax\IncomeTaxSections;
use Illuminate\Support\Collection;

/**
 * Where the owner's cash out of or into a drawer posts (ADR 0044 amendment,
 * S7b-3b, and D2–D6 of S7b-3c; provisional until the CA confirms). It
 * depends on who owns the company (`business.constitution`):
 *
 *  - a company (private, public or one person): a director's money taken
 *    out or put in is that director's loan, both ways to their own account
 *    in Directors' loan accounts (CompanyDirectors). Each is warned about,
 *    never refused (checks()), on that director's balance as on the move's
 *    day, before the move:
 *     - cash in, when it and what is already owed come to ₹20,000 or more
 *       (a loan taken in cash);
 *     - cash out, when ₹20,000 or more is owed before it (a loan repaid in
 *       cash; its penalty equals the amount);
 *     - cash out beyond what is owed: the company lending to a director
 *       (Companies Act, 2013 s.185; a deemed dividend under income tax).
 *    The income tax sections cited follow the move's day
 *    (IncomeTaxSections, ADR 0044 D1). While the shared Directors' loan
 *    account of S7b-3b isn't split, each warning adds sharedNote();
 *  - anyone else (a proprietor, partners, an HUF), or not recorded: the
 *    owner's drawings and capital, as before. Their own capital is not a
 *    loan.
 *
 * The stored reasons (owner_drawings, owner_capital) never change; only
 * the account and the words shown do.
 */
final readonly class OwnerCash
{
    public const SETTING = 'business.constitution';

    /** Constitutions whose owners are directors. */
    public const BY_DIRECTORS = ['private_company', 'one_person_company', 'public_company'];

    /** A loan of ₹20,000 or more is taken and repaid otherwise than in cash (IncomeTaxSections::LOAN_TAKEN_IN_CASH, LOAN_REPAID_IN_CASH). */
    public const LOAN_CASH_LIMIT_PAISE = 2_000_000;

    /** The one account every director shared before S7b-3c: kept, never posted to by a drawer again. */
    public const SHARED_ACCOUNT = 'directors_loan';

    public function __construct(private Settings $settings, private Ledgers $ledgers) {}

    /** Whether the company's owners are directors, so their cash is a loan. */
    public function byDirectors(Company $company): bool
    {
        return in_array((string) $this->settings->get(self::SETTING, $company), self::BY_DIRECTORS, true);
    }

    /** The built-in account a proprietor's or partner's move posts to, by system key. */
    public function accountKey(string $reason): string
    {
        return $reason === ShiftCashReasons::OWNER_CAPITAL ? 'capital' : 'drawings';
    }

    /**
     * What a director's cash move warns about, as voucher flags with their
     * amounts and the sentences shown above the web's second tick and in
     * an Admin's decide form. Empty for anyone else's cash, a petty
     * expense, or a company's move that names no director (it is held).
     *
     * @param  string  $day  the move's day in India
     * @return array<string, array{paise: int, warning: string}> flag => its amount and warning
     */
    public function checks(Company $company, string $reason, int $amountPaise, string $day, ?CompanyDirector $director): array
    {
        if ($director === null || ! in_array($reason, [ShiftCashReasons::OWNER_CAPITAL, ShiftCashReasons::OWNER_DRAWINGS], true) || ! $this->byDirectors($company)) {
            return [];
        }

        return self::checksOn($reason, $amountPaise, $day, $director->name, $this->owedTo($company, $director, $day));
    }

    /**
     * checks() on a balance already known: what the company owes the
     * director before the move (below nil: the director owes the company).
     *
     * @return array<string, array{paise: int, warning: string}>
     */
    public static function checksOn(string $reason, int $amountPaise, string $day, string $directorName, int $owedPaise): array
    {
        $checks = [];

        if ($reason === ShiftCashReasons::OWNER_CAPITAL) {
            $total = max($owedPaise, 0) + $amountPaise;

            if ($total >= self::LOAN_CASH_LIMIT_PAISE) {
                $act = IncomeTaxSections::cite(IncomeTaxSections::LOAN_TAKEN_IN_CASH, $day);
                $checks[VoucherFlag::CASH_LOAN_LIMIT] = ['paise' => $amountPaise, 'warning' => $owedPaise > 0
                    ? (string) __('With the ₹:owed the company already owes :director, this comes to ₹:total. A loan of ₹20,000 or more, counting what is already owed, isn’t to be taken in cash under :act: take it by bank transfer or cheque.', [
                        'owed' => Rupees::shown($owedPaise), 'director' => $directorName, 'total' => Rupees::shown($total), 'act' => $act,
                    ])
                    : (string) __('A loan of ₹20,000 or more isn’t to be taken in cash under :act: take it by bank transfer or cheque.', ['act' => $act])];
            }

            return $checks;
        }

        if ($owedPaise >= self::LOAN_CASH_LIMIT_PAISE) {
            $checks[VoucherFlag::CASH_REPAYMENT_LIMIT] = ['paise' => $amountPaise, 'warning' => (string) __('The company owes :director ₹:owed. Repaying loans or deposits of ₹20,000 or more in cash goes against :act, and the penalty under :penalty equals the amount repaid: repay it by bank transfer or cheque.', [
                'director' => $directorName,
                'owed' => Rupees::shown($owedPaise),
                'act' => IncomeTaxSections::cite(IncomeTaxSections::LOAN_REPAID_IN_CASH, $day),
                'penalty' => IncomeTaxSections::cite(IncomeTaxSections::PENALTY_LOAN_REPAID, $day),
            ])];
        }

        $debit = $amountPaise - $owedPaise;

        if ($debit > 0) {
            $checks[VoucherFlag::DIRECTOR_LOAN_DEBIT] = ['paise' => $debit, 'warning' => (string) __('This leaves :director’s loan account in debit by ₹:amount: the company would be lending to a director. Section 185 of the Companies Act, 2013 restricts loans to directors, and income tax can treat them as a deemed dividend (:act).', [
                'director' => $directorName,
                'amount' => Rupees::shown($debit),
                'act' => IncomeTaxSections::cite(IncomeTaxSections::DEEMED_DIVIDEND, $day),
            ])];
        }

        return $checks;
    }

    /** What the company owes $director as on $day (below nil: in debit). One query. */
    public function owedTo(Company $company, CompanyDirector $director, string $day): int
    {
        return $this->owedToEach($company, collect([$director]), $day)[$director->id] ?? 0;
    }

    /**
     * What the company owes each director as on $day, by director ID. One
     * query, however many.
     *
     * @param  Collection<int, CompanyDirector>  $directors
     * @return array<string, int>
     */
    public function owedToEach(Company $company, Collection $directors, string $day): array
    {
        $balances = $this->ledgers->accountBalances($company, array_values(array_map('strval', $directors->pluck('account_id')->all())), $day);

        return $directors->mapWithKeys(fn (CompanyDirector $director): array => [$director->id => -($balances[$director->account_id] ?? 0)])->all();
    }

    /**
     * What the shared Directors' loan account of S7b-3b holds as on $day
     * (in credit is above nil). One query, and one to find the account.
     */
    public function sharedBalance(Company $company, string $day): int
    {
        $account = Account::query()->where('company_id', $company->id)->where('system_key', self::SHARED_ACCOUNT)->value('id');

        return is_string($account) ? -($this->ledgers->accountBalances($company, [$account], $day)[$account] ?? 0) : 0;
    }

    /**
     * What the shared account holds in each of $companyIds as on $day
     * (in credit is above nil), by company ID; at nil, left out. Two
     * queries, however many companies.
     *
     * @param  list<string>  $companyIds
     * @return array<string, int>
     */
    public function sharedBalances(array $companyIds, string $day): array
    {
        $accounts = $companyIds === [] ? collect() : Account::query()->whereIn('company_id', $companyIds)->where('system_key', self::SHARED_ACCOUNT)->pluck('company_id', 'id');

        if ($accounts->isEmpty()) {
            return [];
        }

        return VoucherLine::query()
            ->toBase()
            ->whereIn('company_id', $companyIds)
            ->whereIn('account_id', $accounts->keys()->all())
            ->where('posting_date', '<=', $day)
            ->groupBy('account_id')
            ->select('account_id')
            ->selectRaw('sum(credit_paise - debit_paise) AS owed')
            ->havingRaw('sum(credit_paise - debit_paise) <> 0')
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $accounts[(string) $row->account_id] => (int) $row->owed])
            ->all();
    }

    /**
     * The line every director's-loan warning adds while the shared account
     * isn't at nil (D6): no director's check can see what it holds.
     */
    public static function sharedNote(int $sharedPaise): ?string
    {
        if ($sharedPaise === 0) {
            return null;
        }

        return (string) __('The shared Directors’ loan account still holds ₹:amount not yet split by director, so this check may be too low.', [
            'amount' => Rupees::shown(abs($sharedPaise)).' '.($sharedPaise < 0 ? __('Dr') : __('Cr')),
        ]);
    }

    /**
     * The reason on the reversal that undoes a pay-out or pay-in at its
     * shift, by the move's own label: a director's cash names the
     * director; the owner's wording stays for proprietors and partners.
     * A reversal keeps the reason it was posted with.
     */
    public function undoReason(Company $company, string $counterName, ShiftCashMove $move): string
    {
        $director = $move->director_id === null ? null : CompanyDirector::query()->find($move->director_id);
        $what = self::label($move->reason, $director !== null || $this->byDirectors($company));

        return $director instanceof CompanyDirector
            ? (string) __('Undone at :counter: :what (:director) recorded by mistake', ['counter' => $counterName, 'what' => $what, 'director' => $director->name])
            : (string) __('Undone at :counter: :what recorded by mistake', ['counter' => $counterName, 'what' => $what]);
    }

    /**
     * What undoing a pay-in warns about: reversing a director's cash in
     * takes back what the company owes them, so while a cash out stands it
     * can leave their account in debit (Companies Act, 2013 s.185), as a
     * cash out would. Only that check: an undo is neither a loan taken nor
     * one repaid in cash. Empty for anything else. Provisional until the
     * CA confirms (ADR 0044 amendment of 25 Dec 2026). Three queries.
     *
     * @param  string  $day  the reversal's day in India
     * @return array<string, array{paise: int, warning: string}> flag => its amount and warning
     */
    public function undoChecks(Company $company, Voucher $original, string $day): array
    {
        if ($original->kind !== 'cash_receipt') {
            return [];
        }

        // The pay-in's credit is the director's own account, if it was a director's.
        $credit = VoucherLine::query()->where('company_id', $company->id)->where('voucher_id', $original->id)->where('credit_paise', '>', 0)->first();
        $director = $credit === null ? null : CompanyDirector::query()->where('company_id', $company->id)->where('account_id', $credit->account_id)->first();

        if ($director === null) {
            return [];
        }

        return array_intersect_key(
            self::checksOn(ShiftCashReasons::OWNER_DRAWINGS, $credit->credit_paise, $day, $director->name, $this->owedTo($company, $director, $day)),
            [VoucherFlag::DIRECTOR_LOAN_DEBIT => true],
        );
    }

    /** What the reason is called for this company, in the reader's language. */
    public static function label(string $reason, bool $byDirectors): string
    {
        if (! $byDirectors) {
            return ShiftCashReasons::label($reason);
        }

        return match ($reason) {
            ShiftCashReasons::OWNER_DRAWINGS => (string) __('Director’s loan: cash out'),
            ShiftCashReasons::OWNER_CAPITAL => (string) __('Director’s loan: cash in'),
            default => ShiftCashReasons::label($reason),
        };
    }
}
