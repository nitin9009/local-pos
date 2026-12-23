<?php

declare(strict_types=1);

namespace App\Settings;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\PlatformAuditLogger;
use App\Audit\RequestContext;
use App\Authorization\PermissionCatalogue;
use App\Authorization\TenantAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\MembershipRole;
use App\Models\PlatformSetting;
use App\Models\SettingValue;
use App\Models\User;
use App\Shifts\PettyExpenseAccounts;
use App\SupportAccess\SupportContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * The one way settings change (ADR 0025 §4): checked against the
 * definition, validated, authorised at the level being changed, and
 * audited with the old and new value in the same transaction.
 */
final readonly class SettingsService
{
    public function __construct(
        private SettingsCatalogue $catalogue,
        private Settings $settings,
        private SeriesCheck $series,
        private PettyExpenseAccounts $expenseAccounts,
        private PermissionCatalogue $permissions,
        private TenantAccess $access,
        private SupportContext $support,
        private Gate $gate,
        private ValidatorFactory $validator,
        private AuditLogger $audit,
        private PlatformAuditLogger $platformAudit,
        private DatabaseManager $db,
    ) {}

    /**
     * Sets $key at $scope: a Counter, Branch or Company, or null for the
     * whole business.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function set(User $actor, string $key, Company|Branch|Counter|null $scope, mixed $value): void
    {
        $definition = $this->catalogue->get($key);
        [$type, $id] = self::scopeOf($scope);
        $this->assertScopeAllowed($definition, $type);
        $this->assertAllowed($actor, $definition['permission'], $scope);

        $value = $this->valid($key, $definition, $value);

        if ($definition['type'] === 'series_format') {
            $problem = $this->series->problem(self::companyOf($scope), [$type, (string) $id, (string) $value, $key]);

            if ($problem !== null) {
                throw new InvalidArgumentException($problem);
            }
        }

        // A company's own accounts (ADR 0042, S5-2): only expense accounts it may pay to.
        if ($definition['type'] === 'expense_accounts' && $scope instanceof Company) {
            $problem = $this->expenseAccounts->refusal($scope, array_values(array_filter((array) $value, is_string(...))));

            if ($problem !== null) {
                throw new InvalidArgumentException($problem);
            }
        }

        $this->db->connection()->transaction(function () use ($actor, $key, $type, $id, $value): void {
            $row = SettingValue::query()->where('key', $key)->where('scope_type', $type)->where('scope_id', $id)->lockForUpdate()->first();
            $old = $row?->value;

            $row ??= new SettingValue;
            $row->forceFill(['key' => $key, 'scope_type' => $type, 'scope_id' => $id, 'value' => $value, 'updated_by' => $actor->id])->save();

            $this->audit->record('setting.changed', null,
                ['key' => $key, 'scope_type' => $type, 'scope_id' => $id, 'value' => $old],
                ['key' => $key, 'scope_type' => $type, 'scope_id' => $id, 'value' => $value],
                RequestContext::fromRequest(request()), $this->actorFor($actor));
        });

        $this->settings->forget();
    }

    /**
     * Removes the value set at $scope, so the level above applies again.
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function reset(User $actor, string $key, Company|Branch|Counter|null $scope): void
    {
        $definition = $this->catalogue->get($key);
        [$type, $id] = self::scopeOf($scope);
        $this->assertScopeAllowed($definition, $type);
        $this->assertAllowed($actor, $definition['permission'], $scope);

        $this->db->connection()->transaction(function () use ($actor, $key, $type, $id): void {
            $row = SettingValue::query()->where('key', $key)->where('scope_type', $type)->where('scope_id', $id)->lockForUpdate()->first();

            if ($row === null) {
                return;
            }

            $old = $row->value;
            SettingValue::query()->whereKey($row->id)->delete();

            $this->audit->record('setting.reset', null,
                ['key' => $key, 'scope_type' => $type, 'scope_id' => $id, 'value' => $old],
                null, RequestContext::fromRequest(request()), $this->actorFor($actor));
        });

        $this->settings->forget();
    }

    /**
     * A Super Admin's platform default (ADR 0025 §2).
     *
     * @throws AuthorizationException|InvalidArgumentException with a translated reason
     */
    public function setPlatform(User $actor, string $key, mixed $value): void
    {
        $definition = $this->catalogue->get($key);
        $this->assertScopeAllowed($definition, 'platform');

        if (! $this->gate->forUser($actor)->allows($definition['permission'])) {
            throw new AuthorizationException((string) __('Only a Super Admin can change platform defaults.'));
        }

        $value = $this->valid($key, $definition, $value);

        $this->db->connection()->transaction(function () use ($actor, $key, $value): void {
            $row = PlatformSetting::query()->lockForUpdate()->find($key);
            $old = $row?->value;

            $row ??= (new PlatformSetting)->forceFill(['key' => $key]);
            $row->forceFill(['value' => $value, 'updated_by' => $actor->id])->save();

            $this->platformAudit->record('setting.changed', Actor::user($actor->id), null, null,
                ['key' => $key, 'scope_type' => 'platform', 'value' => $old],
                ['key' => $key, 'scope_type' => 'platform', 'value' => $value],
                RequestContext::fromRequest(request()));
        });

        $this->settings->forget();
    }

    /** Whether $actor may change $key at $scope: for showing controls; the server checks again. */
    public function canChange(User $actor, string $key, Company|Branch|Counter|null $scope): bool
    {
        try {
            $definition = $this->catalogue->get($key);
            $this->assertScopeAllowed($definition, self::scopeOf($scope)[0]);
            $this->assertAllowed($actor, $definition['permission'], $scope);

            return true;
        } catch (AuthorizationException|InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    public static function scopeOf(Company|Branch|Counter|null $scope): array
    {
        return match (true) {
            $scope instanceof Counter => ['counter', $scope->id],
            $scope instanceof Branch => ['branch', $scope->id],
            $scope instanceof Company => ['company', $scope->id],
            default => ['tenant', null],
        };
    }

    /**
     * @param  array{scopes: list<string>}  $definition
     */
    private function assertScopeAllowed(array $definition, string $type): void
    {
        if (! in_array($type, $definition['scopes'], true)) {
            throw new InvalidArgumentException((string) __('This setting can’t be set at this level.'));
        }
    }

    /**
     * The definition's permission, at the level concerned (ADR 0018). For
     * the whole business, a role for the whole business. A Super Admin in
     * support mode only through an approved elevation (ADR 0024).
     */
    private function assertAllowed(User $actor, string $permission, Company|Branch|Counter|null $scope): void
    {
        $allowed = match (true) {
            $this->support->active() && $this->support->isFor($actor) => $this->gate->forUser($actor)->allows($permission),
            $scope === null => array_filter(
                $this->access->assignmentsHolding($actor, $permission),
                fn (MembershipRole $assignment): bool => $assignment->isTenantWide(),
            ) !== [],
            default => $this->gate->forUser($actor)->allows($permission, [$scope]),
        };

        if (! $allowed) {
            throw new AuthorizationException((string) __('You need the permission “:permission” to change this setting here.', [
                'permission' => __($this->permissions->tenantPermissions()[$permission] ?? $permission),
            ]));
        }
    }

    /**
     * @param  array{label: string, type: string, rules: list<string>, options?: array<string, string>, default: mixed, scopes: list<string>, permission: string, group: string}  $definition
     */
    private function valid(string $key, array $definition, mixed $value): mixed
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        $validator = $this->validator->make(['value' => $value], $this->catalogue->rules($definition), [], ['value' => __($definition['label'])]);

        if ($validator->fails()) {
            throw new InvalidArgumentException((string) $validator->errors()->first());
        }

        $value = $this->catalogue->cast($definition, $value);

        // Lists keep the catalogue's order, so equal choices compare equal.
        if ($definition['type'] === 'list') {
            $value = array_values(array_intersect(array_keys($definition['options'] ?? []), $value));
        }

        return $value;
    }

    private function actorFor(User $actor): Actor
    {
        return $this->support->active() && $this->support->isFor($actor) ? Actor::support($actor->id) : Actor::user($actor->id);
    }

    private static function companyOf(Company|Branch|Counter|null $scope): Company
    {
        return match (true) {
            $scope instanceof Company => $scope,
            $scope instanceof Branch => $scope->company()->firstOrFail(),
            $scope instanceof Counter => $scope->branch->company()->firstOrFail(),
            default => throw new InvalidArgumentException((string) __('An invoice number format is set for a company, a branch or a counter.')),
        };
    }
}
