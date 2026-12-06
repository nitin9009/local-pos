<?php

declare(strict_types=1);

namespace App\Settings;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Counter;
use App\Models\PlatformSetting;
use App\Models\SettingValue;
use App\Tenancy\TenantContext;

/**
 * Reads settings (ADR 0025 §3). Bound scoped: one per request or job.
 *
 * The first read loads all of the current business's values in one query,
 * and the platform defaults in one more; everything after is resolved in
 * memory, from the most specific level the setting allows:
 *     counter → branch → company → tenant → platform → code default.
 * No cache across requests while the cache is the database (ADR 0003);
 * with Redis, a tenant-keyed, versioned cache belongs here and only here.
 */
final class Settings
{
    /** @var array<string, array<string, array<string, mixed>>>|null tenant => "scope_type:scope_id" => key => value */
    private ?array $values = null;

    private ?string $loadedFor = null;

    /** @var array<string, mixed>|null */
    private ?array $platform = null;

    public function __construct(
        private readonly SettingsCatalogue $catalogue,
        private readonly TenantContext $tenants,
    ) {}

    public function get(string $key, Company|Branch|Counter|null $scope = null): mixed
    {
        return $this->explain($key, $scope)['value'];
    }

    /**
     * The value and the level it came from: counter, branch, company,
     * tenant, platform or default.
     *
     * @return array{value: mixed, source: string, source_id: string|null}
     */
    public function explain(string $key, Company|Branch|Counter|null $scope = null): array
    {
        $definition = $this->catalogue->get($key);

        foreach ($this->chain($scope) as [$type, $id]) {
            if (! in_array($type, $definition['scopes'], true)) {
                continue;
            }

            $value = $type === 'platform'
                ? ($this->platformValues()[$key] ?? null)
                : ($this->tenantValues()["{$type}:{$id}"][$key] ?? null);

            if ($value !== null) {
                return ['value' => $this->catalogue->cast($definition, $value), 'source' => $type, 'source_id' => $id === '' ? null : $id];
            }
        }

        return ['value' => $this->catalogue->cast($definition, $definition['default']), 'source' => 'default', 'source_id' => null];
    }

    /**
     * The value stored exactly at $scope, if any: not inherited.
     */
    public function stored(string $key, string $scopeType, ?string $scopeId): mixed
    {
        return $scopeType === 'platform'
            ? ($this->platformValues()[$key] ?? null)
            : ($this->tenantValues()["{$scopeType}:".($scopeId ?? '')][$key] ?? null);
    }

    /** After a change: the next read loads again. */
    public function forget(): void
    {
        $this->values = null;
        $this->loadedFor = null;
        $this->platform = null;
    }

    /**
     * The levels to look at, most specific first.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function chain(Company|Branch|Counter|null $scope): array
    {
        $chain = [];

        if ($scope instanceof Counter) {
            $chain[] = ['counter', $scope->id];
            $scope = $scope->branch;
        }

        if ($scope instanceof Branch) {
            $chain[] = ['branch', $scope->id];
            $chain[] = ['company', $scope->company_id];
        } elseif ($scope instanceof Company) {
            $chain[] = ['company', $scope->id];
        }

        $chain[] = ['tenant', ''];
        $chain[] = ['platform', ''];

        return $chain;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function tenantValues(): array
    {
        $tenantId = $this->tenants->id();

        if ($tenantId === null) {
            return [];
        }

        if ($this->values === null || $this->loadedFor !== $tenantId) {
            $this->values = [$tenantId => []];
            $this->loadedFor = $tenantId;

            foreach (SettingValue::query()->get(['key', 'scope_type', 'scope_id', 'value']) as $row) {
                $this->values[$tenantId][$row->scope_type.':'.($row->scope_id ?? '')][$row->key] = $row->value;
            }
        }

        return $this->values[$tenantId];
    }

    /**
     * @return array<string, mixed>
     */
    private function platformValues(): array
    {
        if ($this->platform === null) {
            $this->platform = [];

            foreach (PlatformSetting::query()->get(['key', 'value']) as $row) {
                $this->platform[$row->key] = $row->value;
            }
        }

        return $this->platform;
    }
}
