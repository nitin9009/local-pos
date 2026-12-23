<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounting\TrialBalance;
use App\Models\Company;
use App\Models\Tenant;
use App\Sales\Exchanges;
use App\Stock\StockLedger;
use App\Tax\TaxRates;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Checks every company's trial balance as on today (ADR 0031): the debits
 * must equal the credits. The database makes every voucher balance, so a
 * difference means something reached the books another way. Also flags
 * any variant at a branch with nothing on hand but a value left over
 * (ADR 0032), which weighted average never leaves, and any exchange whose
 * Exchange adjustments don't net to nil (ADR 0041 §7). Logs the
 * business and company by ID only, never an account's name or a party.
 * Read only; one business's failure never stops the others.
 *
 * Each business is checked inside TenantContext::run, and the command
 * first confirms the database session really is that business's: if it
 * weren't, row-level security would hide every company and the check
 * would pass having checked nothing. That is logged CRITICAL and fails
 * the command.
 *
 * The counts come back from the closures as values. Never pass them by
 * reference through an arrow function (`fn`), which captures by value:
 * it once lost every count and every problem here (CHANGELOG, Dec 2026).
 */
final class BooksCheckCommand extends Command
{
    /** @var string */
    protected $signature = 'books:check';

    /** @var string */
    protected $description = 'Check that every company’s trial balance balances';

    public function handle(TenantContext $tenants, TrialBalance $trialBalance, StockLedger $stock, Exchanges $exchanges): int
    {
        $today = TaxRates::today()->toDateString();
        $businesses = 0;
        $checked = 0;
        $problems = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $businesses++;

            try {
                /** @var array{checked: int, problems: int} $result */
                $result = DB::transaction(fn (): array => $tenants->run(
                    $tenant,
                    fn (): array => $this->checkBusiness($tenant, $trialBalance, $stock, $exchanges, $today),
                ));
                $checked += $result['checked'];
                $problems += $result['problems'];
            } catch (\Throwable $e) {
                $problems++;
                report($e);
            }
        }

        $this->info("Checked {$checked} company trial balance(s) in {$businesses} business(es); {$problems} problem(s).");

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * One business's companies, as that business.
     *
     * @return array{checked: int, problems: int}
     */
    private function checkBusiness(Tenant $tenant, TrialBalance $trialBalance, StockLedger $stock, Exchanges $exchanges, string $today): array
    {
        if (TenantSession::current(DB::connection()) !== $tenant->id) {
            Log::critical('books:check could not set the business on the database session, so row-level security would hide its books.', [
                'tenant_id' => $tenant->id,
            ]);

            return ['checked' => 0, 'problems' => 1];
        }

        $checked = 0;
        $problems = 0;

        foreach (Company::query()->orderBy('id')->get(['id', 'tenant_id']) as $company) {
            $balance = $trialBalance->asOn($company, $today);
            $checked++;

            if (! TrialBalance::check($balance)) {
                $problems++;
                Log::error('books:check found a trial balance that does not balance.', [
                    'tenant_id' => $tenant->id,
                    'company_id' => $company->id,
                    'difference_paise' => $balance['debits'] - $balance['credits'],
                ]);
            }
        }

        // Stock with nothing on hand is worth nothing (ADR 0032): a value
        // left over means something valued it another way.
        foreach ($stock->leftovers($today) as $leftover) {
            $problems++;
            Log::error('books:check found stock with nothing on hand but a value left over.', [
                'tenant_id' => $tenant->id,
                ...$leftover,
            ]);
        }

        // An exchange's credit note and new bill meet in Exchange adjustments,
        // which nets to nil per exchange and for each company (ADR 0041 §7).
        foreach ($exchanges->unsettled() as $unsettled) {
            $problems++;
            Log::error($unsettled['credit_note_id'] === null
                ? 'books:check found Exchange adjustments that do not net to nil for a company.'
                : 'books:check found an exchange whose Exchange adjustments do not net to nil.', [
                    'tenant_id' => $tenant->id,
                    ...$unsettled,
                ]);
        }

        return ['checked' => $checked, 'problems' => $problems];
    }
}
