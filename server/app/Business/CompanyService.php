<?php

declare(strict_types=1);

namespace App\Business;

use App\Accounting\ChartInstaller;
use App\Accounting\FinancialYears;
use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GstState;
use App\Models\MembershipRole;
use App\Models\User;
use App\Settings\Gstin;
use App\Settings\SeriesFormat;
use App\Stock\Godowns;
use App\Support\Refusals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * Creates and changes companies and their branches (ADR 0025 §7, for the
 * setup wizard): companies.manage and branches.manage, checked where they
 * apply, GSTIN with its check character, and every change audited. A new
 * company gets its chart of accounts and financial years (ADR 0031).
 */
final readonly class CompanyService
{
    public function __construct(
        private TenantAccess $access,
        private PermissionCatalogue $permissions,
        private Gate $gate,
        private AuditLogger $audit,
        private ChartInstaller $chart,
        private FinancialYears $years,
        private DatabaseManager $db,
        private Godowns $godowns,
    ) {}

    /**
     * @param  array{name: string, legal_name?: string|null, gstin?: string|null, state_code: string}  $data
     * @param  string|null  $booksBeginOn  1 April of this financial year if left out
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function create(User $actor, array $data, ?string $booksBeginOn = null): Company
    {
        $this->assertTenantWide($actor, 'companies.manage');
        $data = $this->valid($data);

        return $this->saving(function () use ($actor, $data, $booksBeginOn): Company {
            $company = new Company($data);
            $company->save();

            $by = Actor::user($actor->id);
            $this->audit->record('company.created', $company, null, $data, RequestContext::fromRequest(request()), $by);
            $this->chart->install($company, $by);
            $this->years->ensureOpen($company, $by, $booksBeginOn);

            return $company;
        });
    }

    /**
     * @param  array{name: string, legal_name?: string|null, gstin?: string|null, state_code: string}  $data
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function update(User $actor, Company $company, array $data): Company
    {
        $this->assertAt($actor, 'companies.manage', $company);
        $data = $this->valid($data, $company->state_code);

        return $this->saving(function () use ($actor, $company, $data): Company {
            // Saved again unchanged (the profile form saves every field):
            // nothing to write or audit.
            if (! $company->fill($data)->isDirty()) {
                return $company;
            }

            $company->save();

            $this->audit->recordChange('company.changed', $company, RequestContext::fromRequest(request()), Actor::user($actor->id));

            return $company;
        });
    }

    /**
     * The setup wizard's business step: the main company (created on first
     * use, otherwise changed) and, if it has none, its first branch. One
     * transaction, so a refused branch leaves no company behind; each is
     * checked against its own permission and audited.
     *
     * @param  array{name: string, legal_name?: string|null, gstin?: string|null, state_code: string}  $data
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function setUpMain(User $actor, array $data, ?string $branchName, ?string $branchCode, ?string $booksBeginOn = null): Company
    {
        return $this->db->connection()->transaction(function () use ($actor, $data, $branchName, $branchCode, $booksBeginOn): Company {
            $company = Company::query()->whereNull('archived_at')->orderBy('created_at')->first();

            if ($company === null) {
                $company = $this->create($actor, $data, $booksBeginOn);
            } else {
                $company = $this->update($actor, $company, $data);

                if ($booksBeginOn !== null && $booksBeginOn !== $this->years->beginOf($this->years->years($company))) {
                    $this->years->changeBegin($actor, $company, $booksBeginOn);
                }
            }

            if (! Branch::query()->where('company_id', $company->id)->exists()) {
                if ($branchName === null || $branchCode === null || trim($branchName) === '' || trim($branchCode) === '') {
                    throw new InvalidArgumentException((string) __('Give the first branch a name and a short code.'));
                }

                $this->createBranch($actor, $company, $branchName, $branchCode);
            }

            return $company;
        });
    }

    /**
     * A branch code appears in invoice numbers ({BR}), so it uses only
     * letters, digits, "-" and "/".
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function createBranch(User $actor, Company $company, string $name, string $code): Branch
    {
        $this->assertAt($actor, 'branches.manage', $company);
        $name = trim($name);
        $code = strtoupper(trim($code));

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException((string) __('Give the branch a name of up to 150 characters.'));
        }

        if (strlen($code) > 10 || ! SeriesFormat::codeFits($code)) {
            throw new InvalidArgumentException((string) __('A branch code is up to 10 letters, digits, "-" or "/".'));
        }

        return $this->saving(function () use ($actor, $company, $name, $code): Branch {
            $branch = new Branch(['company_id' => $company->id, 'name' => $name, 'code' => $code]);
            $branch->save();

            $this->audit->record('branch.created', $branch, null, ['company_id' => $company->id, 'name' => $name, 'code' => $code], RequestContext::fromRequest(request()), Actor::user($actor->id));
            // Its stock is kept here until Phase 3 brings more godowns (ADR 0032).
            $this->godowns->main($branch, Actor::user($actor->id));

            return $branch;
        });
    }

    /**
     * @param  array{name: string, legal_name?: string|null, gstin?: string|null, state_code: string}  $data
     * @param  string|null  $currentState  the company's state now: a legacy state (25, 28) is kept if unchanged (ADR 0026 §1)
     * @return array{name: string, legal_name: string|null, gstin: string|null, state_code: string}
     */
    private function valid(array $data, ?string $currentState = null): array
    {
        $name = trim($data['name']);
        $legal = trim((string) ($data['legal_name'] ?? ''));
        $gstin = strtoupper(trim((string) ($data['gstin'] ?? '')));
        $state = trim($data['state_code']);

        // Every problem at once, by its field (a FieldErrors is still an
        // InvalidArgumentException for callers that show one message).
        $refusals = new Refusals;

        if ($name === '' || mb_strlen($name) > 150) {
            $refusals->add('name', (string) __('Give the company a name of up to 150 characters.'));
        }

        if (mb_strlen($legal) > 200) {
            $refusals->add('legal_name', (string) __('Keep the legal name to 200 characters.'));
        }

        if (! GstState::allowedForCompany($state, $currentState)) {
            $refusals->add('state_code', (string) __('Choose the company’s state.'));
        } elseif ($gstin !== '') {
            $refusals->check('gstin', fn () => Gstin::assertValid($gstin, $state));
        }

        $refusals->throwIfAny();

        return ['name' => $name, 'legal_name' => $legal === '' ? null : $legal, 'gstin' => $gstin === '' ? null : $gstin, 'state_code' => $state];
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $change
     * @return T
     */
    private function saving(\Closure $change): mixed
    {
        try {
            return $this->db->connection()->transaction($change);
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw new InvalidArgumentException((string) __('Another company or branch in this business already uses that GSTIN or code.'));
            }

            throw $e;
        }
    }

    private function assertTenantWide(User $actor, string $permission): void
    {
        $held = array_filter(
            $this->access->assignmentsHolding($actor, $permission),
            fn (MembershipRole $assignment): bool => $assignment->isTenantWide(),
        );

        if ($held === []) {
            $this->deny($permission);
        }
    }

    private function assertAt(User $actor, string $permission, Company $company): void
    {
        if (! $this->gate->forUser($actor)->allows($permission, [$company])) {
            $this->deny($permission);
        }
    }

    private function deny(string $permission): never
    {
        throw new AuthorizationException((string) __('You need the permission “:permission” to do this.', [
            'permission' => __($this->permissions->tenantPermissions()[$permission] ?? $permission),
        ]));
    }
}
