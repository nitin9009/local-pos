<?php

declare(strict_types=1);

namespace App\SupportAccess;

use App\Authorization\PermissionCatalogue;
use LogicException;

/**
 * What support access may ever use (ADR 0024 §3).
 *
 *  - Read: tenant permissions ending in `.view`, and `reports.*`; never
 *    `support.*`, and never the excluded permissions.
 *  - Write: only what config('support.write_permissions') lists, and never
 *    anything about people, roles, devices, PINs, support or the platform,
 *    never the books: accounts, vouchers, financial years (ADR 0031), and
 *    never billing: sales.* (ADR 0035).
 *  - Excluded entirely: config('support.excluded_permissions'), exports,
 *    downloads and other bulk data, listed by name.
 */
final readonly class SupportPermissions
{
    /** Never writable by support, whatever the configuration says. */
    public const FORBIDDEN_PREFIXES = ['users.', 'roles.', 'devices.', 'support.', 'pins.', 'platform.', 'accounts.', 'vouchers.', 'financial_years.', 'sales.'];

    /** Words that mark a bulk-data permission, which must be excluded by name. */
    public const BULK_WORDS = ['export', 'download', 'backup', 'bulk', 'print'];

    public function __construct(private PermissionCatalogue $catalogue) {}

    /**
     * @return list<string>
     */
    public function readable(): array
    {
        return array_values(array_filter(
            array_keys($this->catalogue->tenantPermissions()),
            fn (string $key): bool => (str_ends_with($key, '.view') || str_starts_with($key, 'reports.'))
                && ! str_starts_with($key, 'support.')
                && ! $this->isExcluded($key)
                // A second layer: unlisted bulk permissions fail SupportPermissionsTest too.
                && ! self::looksBulk($key),
        ));
    }

    /**
     * @return list<string>
     */
    public function writable(): array
    {
        return array_values(array_filter(
            self::configured('write_permissions'),
            fn (string $key): bool => $this->catalogue->isTenant($key) && ! $this->isForbiddenToWrite($key) && ! $this->isExcluded($key) && ! self::looksBulk($key),
        ));
    }

    public function isForbiddenToWrite(string $key): bool
    {
        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function looksBulk(string $key): bool
    {
        foreach (self::BULK_WORDS as $word) {
            if (str_contains($key, $word)) {
                return true;
            }
        }

        return false;
    }

    public function isExcluded(string $key): bool
    {
        return in_array($key, self::configured('excluded_permissions'), true);
    }

    /**
     * Refuses a configuration that would hand support something it must
     * never have. Called at boot.
     *
     * @throws LogicException
     */
    public static function assertSafeConfiguration(): void
    {
        $excluded = self::configured('excluded_permissions');

        foreach (self::configured('write_permissions') as $key) {
            foreach (self::FORBIDDEN_PREFIXES as $prefix) {
                if (str_starts_with($key, $prefix)) {
                    throw new LogicException("support.write_permissions may not contain [{$key}] (ADR 0024).");
                }
            }

            if (in_array($key, $excluded, true)) {
                throw new LogicException("support.write_permissions may not contain the excluded [{$key}] (ADR 0024).");
            }
        }
    }

    /**
     * Catalogue keys that look like bulk data but aren't excluded by name.
     *
     * @return list<string>
     */
    public function unlistedBulkPermissions(): array
    {
        $excluded = self::configured('excluded_permissions');

        return array_values(array_filter(
            array_keys($this->catalogue->tenantPermissions()),
            function (string $key) use ($excluded): bool {
                foreach (self::BULK_WORDS as $word) {
                    if (str_contains($key, $word)) {
                        return ! in_array($key, $excluded, true);
                    }
                }

                return false;
            },
        ));
    }

    /**
     * @return list<string>
     */
    private static function configured(string $name): array
    {
        return array_values(array_map('strval', (array) config("support.{$name}", [])));
    }
}
