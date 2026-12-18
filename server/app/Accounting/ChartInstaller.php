<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\GstState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Gives a company its built-in groups and accounts (ADR 0031). Idempotent,
 * keyed on system_key: what is missing is added, and what the business
 * renamed, moved or archived is left as it is. Called by CompanyService
 * for a new company, and by permissions:sync for every company on every
 * deploy. One audit entry lists everything added.
 */
final readonly class ChartInstaller
{
    public function __construct(
        private AuditLogger $audit,
        private DatabaseManager $db,
    ) {}

    /** @return int groups and accounts added */
    public function install(Company $company, ?Actor $actor = null): int
    {
        return $this->db->connection()->transaction(function () use ($company, $actor): int {
            // One at a time for each company.
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            $groups = $this->groups($company);
            $accounts = $this->accounts($company);

            if ($groups !== [] || $accounts !== []) {
                $this->audit->record('chart.installed', $company, null, ['groups' => $groups, 'accounts' => $accounts], null, $actor ?? Actor::system());
            }

            return count($groups) + count($accounts);
        });
    }

    /** @return list<string> the keys added */
    private function groups(Company $company): array
    {
        $have = AccountGroup::query()->where('company_id', $company->id)->get(['id', 'system_key', 'name', 'archived_at']);
        $taken = self::names($have->whereNull('archived_at')->pluck('name')->all());
        $ids = [];

        foreach ($have as $group) {
            if ($group->system_key !== null) {
                $ids[$group->system_key] = $group->id;
            }
        }

        $rows = [];
        foreach (ChartOfAccounts::GROUPS as $key => [$name, $parent, $nature]) {
            if (isset($ids[$key])) {
                continue;
            }

            $ids[$key] = (string) Str::uuid7();
            $rows[$key] = [
                'id' => $ids[$key],
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                // A parent comes before its children in GROUPS.
                'parent_id' => $parent === null ? null : $ids[$parent],
                'nature' => $nature,
                'name' => self::freeName($name, $taken),
                'system_key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        if ($rows !== []) {
            AccountGroup::query()->insert(array_values($rows));
        }

        return array_keys($rows);
    }

    /** @return list<string> the keys added */
    private function accounts(Company $company): array
    {
        $have = Account::query()->where('company_id', $company->id)->get(['system_key', 'name', 'archived_at']);
        $keys = $have->pluck('system_key')->filter()->all();
        $taken = self::names($have->whereNull('archived_at')->pluck('name')->all());
        $missing = array_diff_key(ChartOfAccounts::accounts(), array_flip(array_map(strval(...), $keys)));

        if ($missing === []) {
            return [];
        }

        $groups = AccountGroup::query()->where('company_id', $company->id)->whereNotNull('system_key')->pluck('id', 'system_key');
        $utgst = GstState::query()->whereKey($company->state_code)->value('intra_state_levy') === 'UTGST';
        $rows = [];

        foreach ($missing as $key => [$name, $group]) {
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
                'group_id' => $groups[$group],
                'name' => self::freeName($utgst ? ChartOfAccounts::UTGST_NAMES[$key] ?? $name : $name, $taken),
                'system_key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        Account::query()->insert($rows);

        return array_keys($missing);
    }

    /**
     * @param  array<array-key, mixed>  $names
     * @return array<string, true>
     */
    private static function names(array $names): array
    {
        return array_fill_keys(array_map(fn (mixed $name): string => mb_strtolower((string) $name), $names), true);
    }

    /**
     * The business may already use the name for its own; the built-in one
     * is needed anyway, so it is numbered.
     *
     * @param  array<string, true>  $taken
     */
    private static function freeName(string $name, array &$taken): string
    {
        $free = $name;

        for ($number = 2; isset($taken[mb_strtolower($free)]); $number++) {
            $free = "{$name} {$number}";
        }

        $taken[mb_strtolower($free)] = true;

        return $free;
    }
}
