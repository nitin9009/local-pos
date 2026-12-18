<?php

declare(strict_types=1);

namespace App\Http\Controllers\Accounting;

use App\Accounting\AccountingAccess;
use App\Accounting\TrialBalance;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use App\Tax\TaxRates;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounts → Trial balance (ADR 0031): every account's balance in a
 * company as on a day, by posting date, with the check that the debits
 * equal the credits. Needs accounts.view at the company.
 */
final class TrialBalanceController extends Controller
{
    public function __construct(
        private readonly TrialBalance $trialBalance,
        private readonly AccountingAccess $access,
    ) {}

    public function index(Request $request, #[CurrentUser] User $user): Response
    {
        $input = $request->validate([
            'company' => ['nullable', 'uuid'],
            'as_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $companies = $this->access->companies($user);
        $company = $this->access->pick($companies, isset($input['company']) ? (string) $input['company'] : null);
        $asOn = isset($input['as_on']) ? (string) $input['as_on'] : TaxRates::today()->toDateString();
        $balance = $company === null ? null : $this->trialBalance->asOn($company, $asOn);

        return Inertia::render('accounting/trial-balance', [
            'companies' => array_map(fn (Company $one): array => ['id' => $one->id, 'name' => $one->name], $companies),
            'book' => $company === null || $balance === null ? null : [
                'company_id' => $company->id,
                'as_on' => $asOn,
                'year_start' => TrialBalance::yearStart($asOn),
                'today' => TaxRates::today()->toDateString(),
                ...$balance,
                'balanced' => TrialBalance::check($balance),
            ],
        ]);
    }
}
