<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Audit\Actor;
use App\Models\Company;

/**
 * Gives every company in use in the current tenant whatever its books are
 * missing (ADR 0031): accounts, and the financial year that has begun.
 * Idempotent: permissions:sync runs it on every deploy, and
 * financial-years:open every night.
 */
final readonly class CompanyBooks
{
    public function __construct(
        private ChartInstaller $chart,
        private FinancialYears $years,
    ) {}

    /** @return int groups, accounts and years added */
    public function prepareAll(): int
    {
        $added = 0;

        foreach (Company::query()->whereNull('archived_at')->orderBy('id')->get() as $company) {
            $added += $this->chart->install($company) + $this->years->ensureOpen($company, Actor::system());
        }

        return $added;
    }
}
