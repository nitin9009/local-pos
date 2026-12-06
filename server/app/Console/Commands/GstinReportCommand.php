<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Tenant;
use App\Settings\Gstin;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Lists companies whose stored GSTIN fails the check character (ADR 0025
 * §5). The check applies to new and changed GSTINs; this finds the ones
 * saved before it, business by business. Changes nothing.
 */
final class GstinReportCommand extends Command
{
    /** @var string */
    protected $signature = 'companies:gstin-report';

    /** @var string */
    protected $description = 'List companies whose GSTIN fails the check character';

    public function handle(TenantContext $tenants): int
    {
        $rows = [];

        foreach (Tenant::query()->orderBy('name')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenants->run($tenant, function () use ($tenant, &$rows): void {
                foreach (Company::query()->whereNotNull('gstin')->orderBy('name')->get(['id', 'name', 'gstin', 'state_code']) as $company) {
                    $refusal = Gstin::refusal((string) $company->gstin, $company->state_code);

                    if ($refusal !== null) {
                        $rows[] = [$tenant->name, $company->name, $company->gstin, $refusal];
                    }
                }
            });
        }

        if ($rows === []) {
            $this->info('Every stored GSTIN passes.');

            return self::SUCCESS;
        }

        $this->table(['Business', 'Company', 'GSTIN', 'Problem'], $rows);

        return self::SUCCESS;
    }
}
