<?php

declare(strict_types=1);

namespace App\Http\Controllers\Masters;

use App\EInvoicing\DeclarationRefused;
use App\EInvoicing\EInvoicing;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\TurnoverDeclaration;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * E-invoicing coverage by PAN (ADR 0026 §6): the companies with a GSTIN
 * that the user may see, grouped by the PAN in it, each PAN's declared
 * turnover by year, and whether it must e-invoice and from when.
 */
final class EInvoicingController extends Controller
{
    public function __construct(private readonly EInvoicing $einvoicing) {}

    /**
     * Four queries, however many companies and years.
     */
    public function index(#[CurrentUser] User $user): Response
    {
        $gate = Gate::forUser($user);
        $companies = Company::query()->whereNull('archived_at')->whereNotNull('gstin')->orderBy('name')->get(['id', 'name', 'gstin'])
            ->filter(fn (Company $company): bool => $gate->allows('taxes.view', [$company]));

        $byPan = [];
        foreach ($companies as $company) {
            $pan = EInvoicing::panOf($company);

            if ($pan !== null) {
                $byPan[$pan][] = $company;
            }
        }
        ksort($byPan);

        $pans = array_map('strval', array_keys($byPan));
        $history = $this->einvoicing->declarationHistory($pans);
        $latest = $this->einvoicing->latestDeclarations($pans, $history);
        $coverage = $this->einvoicing->coverage($pans, $latest);
        $held = $this->einvoicing->coverageHeld($pans, $latest);

        $current = EInvoicing::currentFinancialYear();

        return Inertia::render('masters/einvoicing', [
            'thresholdPaise' => $this->einvoicing->thresholdPaise(),
            'years' => array_map(
                fn (int $year): array => ['value' => $year, 'label' => EInvoicing::yearLabel($year)],
                range($current, EInvoicing::FIRST_YEAR),
            ),
            'pans' => array_map(fn (string $pan): array => [
                'pan' => $pan,
                'companies' => array_map(fn (Company $company): array => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'gstin' => (string) $company->gstin,
                ], $byPan[$pan]),
                'covered_from' => $coverage[$pan] ?? null,
                'can_declare' => collect($byPan[$pan])->contains(fn (Company $company): bool => $gate->allows('taxes.manage', [$company])),
                // Newest year first: the declaration in force, then the corrections it replaced, newest first.
                'declarations' => array_values(array_map(fn (array $declarations): array => [
                    ...self::declaration($declarations[array_key_last($declarations)]),
                    // Coverage that stays although this year no longer supports it: documents were issued under it.
                    'coverage_held_from' => $held[$pan][$declarations[array_key_last($declarations)]->financial_year] ?? null,
                    'replaced' => array_map(self::declaration(...), array_reverse(array_slice($declarations, 0, -1))),
                ], array_reverse($history[$pan] ?? [], true))),
            ], $pans),
        ]);
    }

    public function store(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'company_id' => ['required', 'uuid'],
            'financial_year' => ['required', 'integer'],
            'turnover' => ['required', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        // Typed with Indian grouping (₹5,00,00,000): whole rupees only.
        $rupees = (string) preg_replace('/[₹,\s]/u', '', (string) $input['turnover']);

        if (preg_match('/^[0-9]{1,16}$/', $rupees) !== 1) {
            return back()->withErrors(['turnover' => __('Enter the turnover in whole rupees.')])->withInput();
        }

        $company = Company::query()->findOrFail((string) $input['company_id']);

        try {
            $this->einvoicing->declare($user, $company, (int) $input['financial_year'], (int) $rupees * 100, isset($input['reason']) ? (string) $input['reason'] : null);
        } catch (DeclarationRefused $e) {
            return back()->withErrors([$e->field => $e->getMessage()])->withInput();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['turnover' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Turnover declared. It is in the audit log.')]);

        return back();
    }

    /**
     * @return array{financial_year: int, label: string, turnover_paise: int, reason: string|null, declared_by: string, declared_at: string|null}
     */
    private static function declaration(TurnoverDeclaration $declaration): array
    {
        return [
            'financial_year' => $declaration->financial_year,
            'label' => EInvoicing::yearLabel($declaration->financial_year),
            'turnover_paise' => $declaration->turnover_paise,
            'reason' => $declaration->reason,
            'declared_by' => $declaration->declarer->name ?? '',
            'declared_at' => $declaration->created_at?->toIso8601String(),
        ];
    }
}
