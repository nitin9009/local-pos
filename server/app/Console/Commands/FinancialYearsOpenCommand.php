<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounting\CompanyBooks;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Opens the financial year that has begun, in every company (ADR 0031).
 * Nightly, so 1 April has its year a few minutes after midnight. One
 * business's failure never stops the others.
 */
final class FinancialYearsOpenCommand extends Command
{
    /** @var string */
    protected $signature = 'financial-years:open';

    /** @var string */
    protected $description = 'Open the current financial year in every company that lacks it';

    public function handle(TenantContext $tenants, CompanyBooks $books): int
    {
        $added = 0;
        $failed = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($tenants, $books, &$added, &$failed): void {
            try {
                $added += DB::transaction(fn (): int => $tenants->run($tenant, fn (): int => $books->prepareAll()));
            } catch (\Throwable $e) {
                $failed++;
                report($e);
            }
        });

        $this->info("Added {$added} financial year(s) and account(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
