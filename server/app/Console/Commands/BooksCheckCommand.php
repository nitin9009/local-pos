<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounting\TrialBalance;
use App\Models\Company;
use App\Models\Tenant;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Checks every company's trial balance as on today (ADR 0031): the debits
 * must equal the credits. The database makes every voucher balance, so a
 * difference means something reached the books another way. Logs the
 * business and company by ID only, never an account's name or a party.
 * Read only; one business's failure never stops the others.
 */
final class BooksCheckCommand extends Command
{
    /** @var string */
    protected $signature = 'books:check';

    /** @var string */
    protected $description = 'Check that every company’s trial balance balances';

    public function handle(TenantContext $tenants, TrialBalance $trialBalance): int
    {
        $today = TaxRates::today()->toDateString();
        $checked = 0;
        $failed = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($tenants, $trialBalance, $today, &$checked, &$failed): void {
            try {
                DB::transaction(fn () => $tenants->run($tenant, function () use ($tenant, $trialBalance, $today, &$checked, &$failed): void {
                    foreach (Company::query()->orderBy('id')->get(['id', 'tenant_id']) as $company) {
                        $balance = $trialBalance->asOn($company, $today);
                        $checked++;

                        if (! TrialBalance::check($balance)) {
                            $failed++;
                            Log::error('books:check found a trial balance that does not balance.', [
                                'tenant_id' => $tenant->id,
                                'company_id' => $company->id,
                                'difference_paise' => $balance['debits'] - $balance['credits'],
                            ]);
                        }
                    }
                }));
            } catch (\Throwable $e) {
                $failed++;
                report($e);
            }
        });

        $this->info("Checked {$checked} company trial balance(s); {$failed} problem(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
