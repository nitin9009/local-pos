<?php

declare(strict_types=1);

namespace App\Authorization;

use App\Models\Role;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * Reads config/permissions.php, the only source of permission keys, role
 * limits and system roles (ADR 0004, ADR 0018). Holds no request state.
 */
final class PermissionCatalogue
{
    private const KEY_PATTERN = '/^[a-z_]+(\.[a-z_]+)+$/';

    public function __construct(private readonly Repository $config) {}

    /**
     * @return array<string, string> key => description
     */
    public function tenantPermissions(): array
    {
        /** @var array<string, string> $permissions */
        $permissions = $this->config->get('permissions.tenant', []);

        return $permissions;
    }

    /**
     * @return array<string, string> key => description
     */
    public function platformPermissions(): array
    {
        /** @var array<string, string> $permissions */
        $permissions = $this->config->get('permissions.platform', []);

        return $permissions;
    }

    /**
     * @return list<string>
     */
    public function tenantKeys(): array
    {
        return array_keys($this->tenantPermissions());
    }

    public function isTenant(string $key): bool
    {
        return array_key_exists($key, $this->tenantPermissions());
    }

    /**
     * The manage key that includes $key (ADR 0026 amendment): "taxes.manage"
     * for "taxes.view", when both are tenant permissions. Null otherwise.
     */
    public function includedBy(string $key): ?string
    {
        if (! str_ends_with($key, '.view')) {
            return null;
        }

        $manage = substr($key, 0, -strlen('.view')).'.manage';

        return $this->isTenant($key) && $this->isTenant($manage) ? $manage : null;
    }

    /**
     * $keys plus the view key each manage key in them includes.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public function withIncluded(array $keys): array
    {
        foreach ($keys as $key) {
            if (str_ends_with($key, '.manage')) {
                $view = substr($key, 0, -strlen('.manage')).'.view';

                if ($this->includedBy($view) === $key) {
                    $keys[] = $view;
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** Whether only the Admin role may hold $key (ADR 0031). */
    public function isAdminOnly(string $key): bool
    {
        return in_array($key, (array) $this->config->get('permissions.admin_only', []), true);
    }

    public function isPlatform(string $key): bool
    {
        return array_key_exists($key, $this->platformPermissions());
    }

    /**
     * @return array<string, array{type: string, min?: int, max?: int, label: string}>
     */
    public function limitDefinitions(): array
    {
        /** @var array<string, array{type: string, min?: int, max?: int, label: string}> $limits */
        $limits = $this->config->get('permissions.limits', []);

        return $limits;
    }

    /**
     * A permission group's heading in the user's language ("items" → Items).
     */
    public function groupLabel(string $group): string
    {
        $labels = $this->config->get('permissions.groups', []);

        return (string) __(is_array($labels) && is_string($labels[$group] ?? null) ? $labels[$group] : $group);
    }

    /**
     * A limit's name in the user's language, for messages and forms.
     */
    public function limitLabel(string $limit): string
    {
        return (string) __($this->limitDefinitions()[$limit]['label'] ?? $limit);
    }

    /**
     * @return array<string, array{name: string, level: int, scope_type: string, permissions: list<string>|string, limits: array<string, int|bool>}>
     */
    public function systemRoles(): array
    {
        /** @var array<string, array{name: string, level: int, scope_type: string, permissions: list<string>|string, limits: array<string, int|bool>}> $roles */
        $roles = $this->config->get('permissions.system_roles', []);

        return $roles;
    }

    /**
     * The permission keys a system role starts with.
     *
     * @return list<string>
     */
    public function systemRolePermissions(string $systemKey): array
    {
        $permissions = $this->systemRoles()[$systemKey]['permissions']
            ?? throw new InvalidArgumentException("Unknown system role [{$systemKey}].");

        if (is_string($permissions)) {
            if ($permissions !== '*') {
                throw new InvalidArgumentException("System role [{$systemKey}] lists permissions as [{$permissions}]; use '*' or a list.");
            }

            return $this->tenantKeys();
        }

        return $permissions;
    }

    /**
     * Checks and normalises a full set of limits: every defined limit present,
     * nothing else, each of the right type and within range.
     *
     * @param  array<array-key, mixed>  $limits
     * @return array<string, int|bool>
     */
    public function validLimits(array $limits): array
    {
        $definitions = $this->limitDefinitions();

        $unknown = array_diff(array_map('strval', array_keys($limits)), array_keys($definitions));
        if ($unknown !== []) {
            throw new InvalidArgumentException((string) __('Unknown role limits: :limits.', ['limits' => implode(', ', $unknown)]));
        }

        $valid = [];
        foreach ($definitions as $name => $definition) {
            if (! array_key_exists($name, $limits)) {
                throw new InvalidArgumentException((string) __('Set the :limit.', ['limit' => $this->limitLabel($name)]));
            }

            $value = $limits[$name];

            if ($definition['type'] === 'boolean') {
                if (! is_bool($value)) {
                    throw new InvalidArgumentException((string) __(':limit must be yes or no.', ['limit' => $this->limitLabel($name)]));
                }
                $valid[$name] = $value;

                continue;
            }

            $min = $definition['min'] ?? 0;
            $max = $definition['max'] ?? PHP_INT_MAX;

            if (! is_int($value) || $value < $min || $value > $max) {
                throw new InvalidArgumentException((string) __(':limit must be a whole number from :min to :max.', ['limit' => $this->limitLabel($name), 'min' => $min, 'max' => $max]));
            }
            $valid[$name] = $value;
        }

        return $valid;
    }

    /**
     * The most generous value of each limit across several roles' limits.
     * With no roles, the least generous (nothing allowed).
     *
     * @param  list<array<string, int|bool>>  $sets
     * @return array<string, int|bool>
     */
    public function mostGenerous(array $sets): array
    {
        $result = [];
        foreach ($this->limitDefinitions() as $name => $definition) {
            $boolean = $definition['type'] === 'boolean';
            $value = $boolean ? false : ($definition['min'] ?? 0);

            foreach ($sets as $set) {
                $candidate = $set[$name] ?? null;
                if ($boolean && $candidate === true) {
                    $value = true;
                } elseif (! $boolean && is_int($candidate) && $candidate > $value) {
                    $value = $candidate;
                }
            }

            $result[$name] = $value;
        }

        return $result;
    }

    /**
     * Limits in $limits that are more generous than $ceiling.
     *
     * @param  array<string, int|bool>  $limits
     * @param  array<string, int|bool>  $ceiling
     * @return list<string>
     */
    public function exceeding(array $limits, array $ceiling): array
    {
        $exceeding = [];
        foreach ($this->limitDefinitions() as $name => $definition) {
            $value = $limits[$name] ?? null;
            $allowed = $ceiling[$name] ?? null;

            $over = $definition['type'] === 'boolean'
                ? $value === true && $allowed !== true
                : is_int($value) && (! is_int($allowed) || $value > $allowed);

            if ($over) {
                $exceeding[] = $name;
            }
        }

        return $exceeding;
    }

    /**
     * Problems with the catalogue itself; checked by permissions:sync and a test.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];

        $groups = $this->config->get('permissions.groups', []);

        foreach (array_keys($this->tenantPermissions()) as $key) {
            if (preg_match(self::KEY_PATTERN, $key) !== 1 || str_starts_with($key, 'platform.')) {
                $problems[] = "tenant permission [{$key}] must look like group.action and not start with platform.";
            }

            if (! is_array($groups) || ! isset($groups[explode('.', $key)[0]])) {
                $problems[] = "tenant permission [{$key}] has no heading in permissions.groups";
            }
        }

        foreach (array_keys($this->platformPermissions()) as $key) {
            if (preg_match(self::KEY_PATTERN, $key) !== 1 || ! str_starts_with($key, 'platform.')) {
                $problems[] = "platform permission [{$key}] must start with platform.";
            }
        }

        foreach ((array) $this->config->get('permissions.admin_only', []) as $key) {
            if (! is_string($key) || ! $this->isTenant($key)) {
                $problems[] = 'permissions.admin_only lists something that is not a tenant permission';
            }
        }

        foreach ($this->systemRoles() as $systemKey => $role) {
            foreach ($this->systemRolePermissions($systemKey) as $key) {
                if ($systemKey !== Role::ADMIN && $this->isAdminOnly($key)) {
                    $problems[] = "system role [{$systemKey}] lists [{$key}], which only Admins may hold";
                }

                if (! $this->isTenant($key)) {
                    $problems[] = "system role [{$systemKey}] lists [{$key}], which is not a tenant permission";
                }
            }

            try {
                $this->validLimits($role['limits']);
            } catch (InvalidArgumentException $e) {
                $problems[] = "system role [{$systemKey}]: {$e->getMessage()}";
            }
        }

        return $problems;
    }
}
