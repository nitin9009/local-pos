<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Audit\Actor;
use App\Models\Company;
use App\Stock\Godowns;

/**
 * Gives every company in use in the current tenant whatever its books are
 * missing (ADR 0031): accounts, and the financial year that has begun;
 * and every branch its main godown (ADR 0032).
 * Idempotent: permissions:sync runs it on every deploy, and
 * financial-years:open every night.
 */
final readonly class CompanyBooks
{
    public function __construct(
        private ChartInstaller $chart,
        private FinancialYears $years,
        private Godowns $godowns,
    ) {}

    /** @return int groups, accounts, years and godowns added */
    public function prepareAll(): int
    {
        $added = 0;

        foreach (Company::query()->whereNull('archived_at')->orderBy('id')->get() as $company) {
            $added += $this->chart->install($company) + $this->years->ensureOpen($company, Actor::system());
        }

        return $added + $this->godowns->prepareAll();
    }
}
