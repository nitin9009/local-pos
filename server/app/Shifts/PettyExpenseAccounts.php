<?php

declare(strict_types=1);

namespace App\Shifts;

use App\Accounting\ChartOfAccounts;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Settings\Settings;
use Illuminate\Support\Collection;

/**
 * The expense accounts a drawer may pay petty expenses to (ADR 0042
 * amendment, S5-2): chosen by an Admin in `shifts.petty_expense_accounts`,
 * per company, up to MAX. Only an active account under Direct or Indirect
 * expenses that cash can pay: never one the application posts to itself
 * (Cost of goods sold, Round-off, Cash short or over, Stock written off),
 * nor one nobody pays in cash (NEVER_CASH). Two queries.
 */
final readonly class PettyExpenseAccounts
{
    public const SETTING = 'shifts.petty_expense_accounts';

    public const MAX = 10;

    /**
     * Built-in accounts the business may post to but never pays in cash,
     * so never a petty expense (#135's staging fix). The accounts the
     * application posts to itself are ChartOfAccounts::REQUIRED, refused
     * as well (notPaidInCash()).
     *
     *  - depreciation: a book entry for wear on fixed assets, no payment;
     *  - discount_given: a reduction of what a customer pays, no payment.
     */
    public const NEVER_CASH = ['depreciation', 'discount_given'];

    /** The expense groups a petty expense's account is under. */
    private const ROOTS = ['direct_expenses', 'indirect_expenses'];

    public function __construct(private Settings $settings) {}

    /**
     * Accounts that may be chosen, by name.
     *
     * @return Collection<int, Account>
     */
    public function eligible(Company $company): Collection
    {
        $groups = AccountGroup::query()->where('company_id', $company->id)->get(['id', 'parent_id', 'system_key', 'nature'])->keyBy('id');
        $roots = [];

        foreach ($groups as $group) {
            $root = $group;

            // Groups nest a few levels at most; the guard stops a loop.
            for ($depth = 0; $root->parent_id !== null && $depth < 20; $depth++) {
                $parent = $groups->get($root->parent_id);

                if (! $parent instanceof AccountGroup) {
                    break;
                }

                $root = $parent;
            }

            if ($group->nature === 'expense' && in_array($root->system_key, self::ROOTS, true)) {
                $roots[] = $group->id;
            }
        }

        return Account::query()
            ->where('company_id', $company->id)
            ->whereIn('group_id', $roots)
            ->whereNull('archived_at')
            ->get(['id', 'tenant_id', 'company_id', 'group_id', 'name', 'system_key', 'archived_at'])
            ->reject(fn (Account $account): bool => self::notPaidInCash($account->system_key))
            ->sortBy(fn (Account $account): string => mb_strtolower($account->shownName()))
            ->values();
    }

    /** Whether an account with $systemKey is never a petty expense. */
    public static function notPaidInCash(?string $systemKey): bool
    {
        return ChartOfAccounts::isRequired($systemKey) || in_array($systemKey, self::NEVER_CASH, true);
    }

    /**
     * The chosen accounts at $company that may still be paid to, in the
     * order chosen.
     *
     * @return Collection<int, Account>
     */
    public function chosen(Company $company): Collection
    {
        /** @var list<string> $ids */
        $ids = (array) $this->settings->get(self::SETTING, $company);

        if ($ids === []) {
            return collect();
        }

        $eligible = $this->eligible($company)->keyBy('id');

        return collect($ids)->map(fn (string $id): ?Account => $eligible->get($id))->filter()->values();
    }

    /**
     * Why $ids can't be the company's list, or null.
     *
     * @param  list<string>  $ids
     */
    public function refusal(Company $company, array $ids): ?string
    {
        if (count($ids) > self::MAX) {
            return (string) __('Choose up to :count accounts.', ['count' => self::MAX]);
        }

        $eligible = $this->eligible($company)->keyBy('id');

        foreach ($ids as $id) {
            if (! $eligible->has($id)) {
                return (string) __('Choose active accounts under Direct or Indirect expenses that are paid in cash, other than those the software posts to itself.');
            }
        }

        return null;
    }
}
