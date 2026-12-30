<?php

declare(strict_types=1);

namespace App\Sync;

use App\EInvoicing\EInvoicing;
use App\Models\Counter;
use App\Models\FinancialYear;
use App\Sales\HsnRule;
use App\Sales\ShopDetails;
use LogicException;

/**
 * The shop a counter bills as, sent in full on every pull's first page
 * (ADR 0038 amendment of 28 Dec 2026): the company of the counter's own
 * branch, never another company of the business, and only what that shop
 * prints or bills by. No cost, margin or customer data.
 *
 * The counter works a bill's tax out from it offline: the shop's state
 * decides CGST and SGST or IGST, the GSTIN decides whether it may bill at
 * all, the HSN length by financial year (HsnRule) and the day e-invoicing
 * starts decide what a B2B bill needs. The branch and counter codes are
 * for its invoice numbers ({BR}, {CTR}). The turnover itself is never
 * sent, only whether it needs 6-digit HSN codes, for this financial year
 * and the next, so a counter offline over 31 March still knows.
 *
 * And the company's annual returns (A7-0): for each of its financial years
 * from last year on, the day it ends and the day its annual return was
 * filed, if it was. A return at the counter works out from them, by
 * CreditNoteCutoff, whether its credit note may reduce GST (CGST s.34(2)).
 * A year not listed has no return filed; an older year's cutoff has passed.
 */
final readonly class CounterShop
{
    /** Financial years sent, from this one. */
    public const YEARS = 2;

    public function __construct(
        private ShopDetails $details,
        private EInvoicing $einvoicing,
    ) {}

    /**
     * @return array{
     *     company_id: string,
     *     name: string,
     *     legal_name: string,
     *     address: string,
     *     signatory: string,
     *     gstin: string|null,
     *     state_code: string,
     *     branch_code: string,
     *     counter_code: string|null,
     *     six_digit_hsn: list<array{financial_year: int, required: bool}>,
     *     einvoicing_from: string|null,
     *     annual_returns: list<array{ends_on: string, annual_return_filed_on: string|null}>,
     * }
     */
    public function of(Counter $counter): array
    {
        $counter->loadMissing('branch.company');
        $branch = $counter->branch;
        // A foreign key: every branch has its company.
        $company = $branch->company ?? throw new LogicException('A branch without its company.');
        $details = $this->details->current($company, $branch);

        $pan = EInvoicing::panOf($company);
        $years = $pan === null ? [] : ($this->einvoicing->latestDeclarations([$pan])[$pan] ?? []);
        $from = $pan === null ? null : $this->einvoicing->coverage([$pan], [$pan => $years])[$pan];

        $hsn = [];
        $first = EInvoicing::currentFinancialYear();

        for ($year = $first; $year < $first + self::YEARS; $year++) {
            $turnover = EInvoicing::turnoverForYear($years, $year);
            $hsn[] = ['financial_year' => $year, 'required' => HsnRule::digits(false, $turnover) === 6];
        }

        return [
            'company_id' => $company->id,
            'name' => $details['name'],
            'legal_name' => $details['legal_name'],
            'address' => $details['address'],
            'signatory' => $details['signatory'],
            'gstin' => $company->gstin,
            'state_code' => $company->state_code,
            'branch_code' => $branch->code,
            'counter_code' => $counter->code,
            'six_digit_hsn' => $hsn,
            'einvoicing_from' => $from,
            'annual_returns' => $this->annualReturns($company->id, $first),
        ];
    }

    /**
     * The company's financial years from the one before $first on: one query.
     *
     * @return list<array{ends_on: string, annual_return_filed_on: string|null}>
     */
    private function annualReturns(string $companyId, int $first): array
    {
        return array_values(FinancialYear::query()
            ->where('company_id', $companyId)
            ->where('ends_on', '>=', ($first - 1).'-04-01')
            ->orderBy('ends_on')
            ->get(['ends_on', 'annual_return_filed_on'])
            ->map(fn (FinancialYear $year): array => [
                'ends_on' => $year->ends_on->toDateString(),
                'annual_return_filed_on' => $year->annual_return_filed_on?->toDateString(),
            ])->all());
    }
}
