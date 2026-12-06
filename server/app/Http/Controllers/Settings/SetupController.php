<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Business\CompanyService;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Settings\SeriesFormat;
use App\Settings\Settings;
use App\Settings\SettingsService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The setup wizard skeleton (ADR 0025 §7): business profile, invoice
 * format, printer test and first items. Progress is the tenant setting
 * setup.completed_steps; every step can be skipped and revisited.
 */
final class SetupController extends Controller
{
    public const STEPS = ['business', 'invoice', 'printer', 'items'];

    private const PROGRESS = 'setup.completed_steps';

    public function __construct(
        private readonly Settings $settings,
        private readonly SettingsService $service,
        private readonly CompanyService $companies,
    ) {}

    public function show(): Response
    {
        $company = Company::query()->whereNull('archived_at')->orderBy('created_at')->first();
        $branch = $company === null ? null : Branch::query()->where('company_id', $company->id)->whereNull('archived_at')->orderBy('created_at')->first();
        $format = $company === null ? null : $this->settings->get('billing.series_format', $company);

        return Inertia::render('setup/index', [
            'steps' => self::STEPS,
            'done' => $this->done(),
            'company' => $company === null ? null : [
                'name' => $company->name,
                'legal_name' => $company->legal_name,
                'gstin' => $company->gstin,
                'state_code' => $company->state_code,
            ],
            'hasBranch' => $branch !== null,
            'states' => config('gst.states'),
            'format' => $format,
            'preview' => [
                'year' => SeriesFormat::yearOf(CarbonImmutable::now()),
                'branch' => $branch->code ?? 'BR1',
                'counter' => 'C1',
            ],
        ]);
    }

    /**
     * Step 1: the main company (created on first use) and its first branch.
     */
    public function business(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'gstin' => ['nullable', 'string', 'max:15'],
            'state_code' => ['required', 'string', 'size:2'],
            'branch_name' => ['nullable', 'string', 'max:150'],
            'branch_code' => ['nullable', 'string', 'max:10'],
        ]);

        // One transaction: a refused branch leaves no half-made company.
        return $this->attempt(fn () => DB::transaction(function () use ($user, $input): void {
            $data = [
                'name' => (string) $input['name'],
                'legal_name' => isset($input['legal_name']) ? (string) $input['legal_name'] : null,
                'gstin' => isset($input['gstin']) ? (string) $input['gstin'] : null,
                'state_code' => (string) $input['state_code'],
            ];

            $company = Company::query()->whereNull('archived_at')->orderBy('created_at')->first();
            $company = $company === null ? $this->companies->create($user, $data) : $this->companies->update($user, $company, $data);

            if (! Branch::query()->where('company_id', $company->id)->exists()) {
                if (! isset($input['branch_name'], $input['branch_code'])) {
                    throw new InvalidArgumentException((string) __('Give the first branch a name and a short code.'));
                }

                $this->companies->createBranch($user, $company, (string) $input['branch_name'], (string) $input['branch_code']);
            }

            $this->markDone($user, 'business');
        }), __('Business profile saved.'));
    }

    /**
     * Step 2: the invoice number format for the main company.
     */
    public function invoice(Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        $format = (string) $request->validate(['format' => ['required', 'string', 'max:64']])['format'];

        return $this->attempt(function () use ($user, $format): void {
            $company = Company::query()->whereNull('archived_at')->orderBy('created_at')->first()
                ?? throw new InvalidArgumentException((string) __('Save the business profile first.'));

            $this->service->set($user, 'billing.series_format', $company, $format);
            $this->markDone($user, 'invoice');
        }, __('Invoice number format saved.'));
    }

    /**
     * Steps 3 and 4 are placeholders until the counter app and the item
     * masters: marking them done, or skipped, is all there is.
     */
    public function complete(#[CurrentUser] User $user, string $step): RedirectResponse
    {
        abort_unless(in_array($step, ['printer', 'items'], true), 404);

        return $this->attempt(fn () => $this->markDone($user, $step), __('Step marked as done.'));
    }

    /**
     * For the dashboard prompt: how far setup has got.
     *
     * @return array{done: int, total: int}
     */
    public static function progress(Settings $settings): array
    {
        $done = array_intersect(self::STEPS, (array) $settings->get(self::PROGRESS));

        return ['done' => count($done), 'total' => count(self::STEPS)];
    }

    /**
     * @return list<string>
     */
    private function done(): array
    {
        return array_values(array_map('strval', (array) $this->settings->get(self::PROGRESS)));
    }

    private function markDone(User $user, string $step): void
    {
        $done = $this->done();

        if (! in_array($step, $done, true)) {
            $this->service->set($user, self::PROGRESS, null, [...$done, $step]);
        }
    }

    /**
     * @param  Closure(): mixed  $action
     */
    private function attempt(Closure $action, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (AuthorizationException|InvalidArgumentException $e) {
            return back()->withErrors(['setup' => $e->getMessage()])->withInput();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $done]);

        return back();
    }
}
