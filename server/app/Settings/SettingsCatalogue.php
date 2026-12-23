<?php

declare(strict_types=1);

namespace App\Settings;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/**
 * The settings definitions in config/settings.php (ADR 0025 §1).
 *
 * @phpstan-type Definition array{label: string, group: string, type: string, default: mixed, scopes: list<string>, permission: string, rules: list<string>, options?: array<string, string>, counter?: bool, retired?: bool}
 */
final readonly class SettingsCatalogue
{
    public const TYPES = ['bool', 'int', 'string', 'enum', 'list', 'paise', 'basis_points', 'series_format', 'expense_accounts'];

    public const SCOPES = ['platform', 'tenant', 'company', 'branch', 'counter'];

    /** Words that would mean a secret is being stored as a setting. */
    public const SECRET_WORDS = ['secret', 'password', 'token', 'key_', 'api_key', 'credential'];

    public function __construct(private Repository $config) {}

    /**
     * @return array<string, Definition>
     */
    public function all(): array
    {
        /** @var array<string, Definition> $definitions */
        $definitions = (array) $this->config->get('settings.definitions', []);

        return $definitions;
    }

    /**
     * @return Definition
     *
     * @throws InvalidArgumentException when unknown or retired
     */
    public function get(string $key): array
    {
        $definition = $this->all()[$key] ?? null;

        if ($definition === null || ($definition['retired'] ?? false)) {
            throw new InvalidArgumentException((string) __('There is no setting called :key.', ['key' => $key]));
        }

        return $definition;
    }

    public function has(string $key): bool
    {
        $definition = $this->all()[$key] ?? null;

        return $definition !== null && ! ($definition['retired'] ?? false);
    }

    /**
     * @return array<string, string> group key => English label
     */
    public function groups(): array
    {
        /** @var array<string, string> $groups */
        $groups = (array) $this->config->get('settings.groups', []);

        return $groups;
    }

    /**
     * Laravel validation rules for a value of this setting: its type, then
     * its own rules. Special formats (series) are checked by the service.
     *
     * @param  Definition  $definition
     * @return array<string, list<mixed>>
     */
    public function rules(array $definition): array
    {
        $options = array_keys($definition['options'] ?? []);
        $own = $definition['rules'];

        return match ($definition['type']) {
            'bool' => ['value' => ['present', 'boolean']],
            'int', 'paise', 'basis_points' => ['value' => ['required', 'integer', ...$own]],
            'string' => ['value' => ['present', 'nullable', 'string', ...$own]],
            'enum' => ['value' => ['required', 'string', 'in:'.implode(',', $options), ...$own]],
            'list' => ['value' => ['present', 'array', ...$own], 'value.*' => ['string', 'distinct', 'in:'.implode(',', $options)]],
            'series_format' => ['value' => ['required', 'string', 'max:64', ...$own]],
            // A company's accounts, checked by the service (PettyExpenseAccounts).
            'expense_accounts' => ['value' => ['present', 'array', ...$own], 'value.*' => ['string', 'uuid', 'distinct']],
            default => ['value' => ['prohibited']],
        };
    }

    /**
     * A stored or default value in its type.
     *
     * @param  Definition  $definition
     */
    public function cast(array $definition, mixed $value): mixed
    {
        return match ($definition['type']) {
            'bool' => (bool) $value,
            'int', 'paise', 'basis_points' => (int) $value,
            'list' => array_values(array_map('strval', (array) $value)),
            'expense_accounts' => array_values(array_map(fn ($id): string => strtolower((string) $id), (array) $value)),
            default => $value === null ? '' : (string) $value,
        };
    }

    /**
     * Problems with the catalogue itself; empty when sound
     * (SettingsCatalogueTest).
     *
     * @param  list<string>  $permissions  every permission key in the catalogue
     * @return list<string>
     */
    public function problems(array $permissions): array
    {
        $problems = [];
        /** @var array<string, array<string, mixed>> $raw */
        $raw = (array) $this->config->get('settings.definitions', []);

        foreach ($raw as $key => $definition) {
            if (preg_match('/^[a-z_]+\.[a-z_.]+$/', $key) !== 1) {
                $problems[] = "{$key}: keys are group.name in lower case";
            }

            foreach (self::SECRET_WORDS as $word) {
                if (str_contains($key, $word)) {
                    $problems[] = "{$key}: settings never hold secrets";
                }
            }

            if (! in_array($definition['type'] ?? null, self::TYPES, true)) {
                $problems[] = "{$key}: unknown type";
            }

            $scopes = (array) ($definition['scopes'] ?? []);
            if ($scopes === [] || array_diff($scopes, self::SCOPES) !== []) {
                $problems[] = "{$key}: unknown or no scopes";
            }

            if (! in_array($definition['permission'] ?? null, $permissions, true)) {
                $problems[] = "{$key}: unknown permission";
            }

            if (! array_key_exists((string) ($definition['group'] ?? ''), $this->groups())) {
                $problems[] = "{$key}: unknown group";
            }

            if (in_array($definition['type'] ?? null, ['enum', 'list'], true) && ($definition['options'] ?? []) === []) {
                $problems[] = "{$key}: needs options";
            }
        }

        return $problems;
    }
}
