<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountingAccess;
use App\Accounting\Ledgers;
use App\Accounting\TrialBalance;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Company;
use App\Models\Party;
use App\Models\User;
use App\Models\VoucherLine;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The ledger of one account, or of one party in a company (ADR 0031): its
 * lines between two days by posting date, with the balance before them,
 * a running balance, and the totals. Needs accounts.view at the company.
 * Income and expense accounts start each financial year at nil.
 */
final class LedgersController extends Controller
{
    public function __construct(
        private readonly Ledgers $ledgers,
        private readonly AccountingAccess $access,
    ) {}

    public function account(Request $request, string $account, #[CurrentUser] User $user): Response
    {
        $period = $this->period($request);
        // Found once the tenant is set, not by route binding (row-level security).
        $account = Account::query()->with('group:id,nature,name,system_key')->findOrFail($account);
        $company = Company::query()->findOrFail($account->company_id);
        abort_unless($this->access->can($user, 'accounts.view', $company), 403);

        [$from, $to, $after] = $period;
        $countFrom = in_array($account->group->nature, ['income', 'expense'], true) ? TrialBalance::yearStart($from) : null;
        $totals = $this->ledgers->accountTotals($company, $account->id, $from, $to, $countFrom, $after);
        $lines = $this->ledgers->accountLines($company, $account->id, $from, $to, $after, Ledgers::PAGE + 1);

        return Inertia::render('accounting/ledger', [
            'subject' => [
                'kind' => 'account',
                'id' => $account->id,
                'name' => $account->shownName(),
                'group' => $account->group->shownName(),
                'company_id' => $company->id,
                'company' => $company->name,
                'resets_yearly' => $countFrom !== null,
            ],
            'statement' => $this->statement($company, $from, $to, $after, $totals, $lines, fn (VoucherLine $line): ?string => $line->party?->name),
        ]);
    }

    public function party(Request $request, string $party, #[CurrentUser] User $user): Response
    {
        $period = $this->period($request, ['company' => ['nullable', 'uuid']]);
        $party = Party::query()->findOrFail($party);
        $companies = $this->access->companies($user);
        $company = $this->access->pick($companies, $request->filled('company') ? (string) $request->query('company') : null);
        abort_if($company === null, 403);

        [$from, $to, $after] = $period;
        $totals = $this->ledgers->partyTotals($company, $party->id, $from, $to, $after);
        $lines = $this->ledgers->partyLines($company, $party->id, $from, $to, $after, Ledgers::PAGE + 1);

        return Inertia::render('accounting/ledger', [
            'subject' => [
                'kind' => 'party',
                'id' => $party->id,
                'name' => $party->name,
                'group' => null,
                'company_id' => $company->id,
                'company' => $company->name,
                'resets_yearly' => false,
            ],
            'companies' => array_map(fn (Company $one): array => ['id' => $one->id, 'name' => $one->name], $companies),
            'statement' => $this->statement($company, $from, $to, $after, $totals, $lines, fn (VoucherLine $line): string => $line->account->shownName()),
        ]);
    }

    /**
     * The days asked for, by posting date: by default the financial year
     * so far. Then the page: [posting date, line ID] of the last line on
     * the pages before it.
     *
     * @param  array<string, list<string>>  $more
     * @return array{0: string, 1: string, 2: array{0: string, 1: string}|null}
     *
     * @throws ValidationException
     */
    private function period(Request $request, array $more = []): array
    {
        $input = $request->validate([
            ...$more,
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'after' => ['nullable', 'uuid'],
            'after_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $to = isset($input['to']) ? (string) $input['to'] : TaxRates::today()->toDateString();
        $from = isset($input['from']) ? (string) $input['from'] : TrialBalance::yearStart($to);

        if ($from > $to) {
            throw ValidationException::withMessages(['to' => (string) __('Choose an end date on or after the start date.')]);
        }

        $after = isset($input['after'], $input['after_date']) ? [(string) $input['after_date'], (string) $input['after']] : null;

        return [$from, $to, $after];
    }

    /**
     * @param  array{0: string, 1: string}|null  $after
     * @param  array{opening: int, debits: int, credits: int, carried: int}  $totals
     * @param  Collection<int, VoucherLine>  $lines  one more than a page, when there are more
     * @param  \Closure(VoucherLine): ?string  $own  the line's party (an account's ledger) or account (a party's)
     * @return array<string, mixed>
     */
    private function statement(Company $company, string $from, string $to, ?array $after, array $totals, Collection $lines, \Closure $own): array
    {
        $next = null;

        if ($lines->count() > Ledgers::PAGE) {
            $lines = $lines->take(Ledgers::PAGE);
            $last = $lines->last();
            $next = $last === null ? null : ['date' => $last->posting_date->toDateString(), 'id' => $last->id];
        }

        $others = $this->ledgers->otherLines($company, $lines);
        $balance = $totals['opening'] + $totals['carried'];
        $rows = [];

        foreach ($lines as $line) {
            $balance += $line->debit_paise - $line->credit_paise;
            $rows[] = [
                'id' => $line->id,
                'posting_date' => $line->posting_date->toDateString(),
                'document_date' => $line->voucher->document_date->toDateString(),
                'reported_late' => $line->voucher->reported_late,
                'voucher_id' => $line->voucher_id,
                'number' => $line->voucher->number,
                'kind' => $line->voucher->shownKind(),
                'narration' => $line->voucher->narration,
                'own' => $own($line),
                'particulars' => self::particulars($line, $others[$line->voucher_id] ?? []),
                'debit_paise' => $line->debit_paise,
                'credit_paise' => $line->credit_paise,
                'balance_paise' => $balance,
            ];
        }

        return [
            'from' => $from,
            'to' => $to,
            'today' => TaxRates::today()->toDateString(),
            'opening_paise' => $totals['opening'],
            'brought_forward_paise' => $after === null ? null : $totals['opening'] + $totals['carried'],
            'debits_paise' => $totals['debits'],
            'credits_paise' => $totals['credits'],
            'closing_paise' => $totals['opening'] + $totals['debits'] - $totals['credits'],
            'lines' => $rows,
            'next' => $next,
        ];
    }

    /**
     * What the line was against: the voucher's lines on the other side,
     * by party where they name one. Null when there are several.
     *
     * @param  list<VoucherLine>  $others  all of the voucher's lines
     * @return array{name: string|null, several: bool}
     */
    private static function particulars(VoucherLine $line, array $others): array
    {
        $names = [];

        foreach ($others as $other) {
            $opposite = $line->debit_paise > 0 ? $other->credit_paise > 0 : $other->debit_paise > 0;

            if ($other->id !== $line->id && $opposite) {
                $names[$other->party->name ?? $other->account->shownName()] = true;
            }
        }

        return count($names) === 1
            ? ['name' => (string) array_key_first($names), 'several' => false]
            : ['name' => null, 'several' => count($names) > 1];
    }
}
