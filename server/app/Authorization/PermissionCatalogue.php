<?php

declare(strict_types=1);

namespace App\Authorization;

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

    public function isPlatform(string $key): bool
    {
        return array_key_exists($key, $this->platformPermissions());
    }

    /**
     * @return array<string, array{type: string, min?: int, max?: int}>
     */
    public function limitDefinitions(): array
    {
        /** @var array<string, array{type: string, min?: int, max?: int}> $limits */
        $limits = $this->config->get('permissions.limits', []);

        return $limits;
    }

    /**
     * @return array<string, array{name: string, level: int, scope_type: string, requires_two_factor: bool, permissions: list<string>|string, limits: array<string, int|bool>}>
     */
    public function systemRoles(): array
    {
        /** @var array<string, array{name: string, level: int, scope_type: string, requires_two_factor: bool, permissions: list<string>|string, limits: array<string, int|bool>}> $roles */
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
            throw new InvalidArgumentException('Unknown role limits: '.implode(', ', $unknown).'.');
        }

        $valid = [];
        foreach ($definitions as $name => $definition) {
            if (! array_key_exists($name, $limits)) {
                throw new InvalidArgumentException("The role limit [{$name}] is missing.");
            }

            $value = $limits[$name];

            if ($definition['type'] === 'boolean') {
                if (! is_bool($value)) {
                    throw new InvalidArgumentException("The role limit [{$name}] must be true or false.");
                }
                $valid[$name] = $value;

                continue;
            }

            $min = $definition['min'] ?? 0;
            $max = $definition['max'] ?? PHP_INT_MAX;

            if (! is_int($value) || $value < $min || $value > $max) {
                throw new InvalidArgumentException("The role limit [{$name}] must be a whole number from {$min} to {$max}.");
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

        foreach (array_keys($this->tenantPermissions()) as $key) {
            if (preg_match(self::KEY_PATTERN, $key) !== 1 || str_starts_with($key, 'platform.')) {
                $problems[] = "tenant permission [{$key}] must look like group.action and not start with platform.";
            }
        }

        foreach (array_keys($this->platformPermissions()) as $key) {
            if (preg_match(self::KEY_PATTERN, $key) !== 1 || ! str_starts_with($key, 'platform.')) {
                $problems[] = "platform permission [{$key}] must start with platform.";
            }
        }

        foreach ($this->systemRoles() as $systemKey => $role) {
            foreach ($this->systemRolePermissions($systemKey) as $key) {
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
