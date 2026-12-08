<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Authorization\PermissionCatalogue;
use App\Authorization\SystemRoles;
use App\Masters\DefaultMasters;
use App\Models\Permission;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the permission catalogue from config/permissions.php into the
 * permissions table, then installs any missing system role, and any missing
 * default unit, conversion and tax rate (ADR 0026), in every tenant
 * (ADR 0018). Idempotent upserts, never deletes: a key that left the
 * catalogue is retired. Runs on every deploy, after migrations, and in CI.
 */
final class PermissionsSyncCommand extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Sync the permission catalogue; install missing system roles and default masters in every tenant';

    public function handle(PermissionCatalogue $catalogue, SystemRoles $systemRoles, DefaultMasters $masters, TenantContext $tenants): int
    {
        $problems = $catalogue->problems();

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        $catalogueCounts = DB::transaction(fn (): array => $this->syncCatalogue($catalogue));
        $this->info(sprintf(
            'Permissions: %d in the catalogue, %d added, %d retired.',
            $catalogueCounts['total'],
            $catalogueCounts['added'],
            $catalogueCounts['retired'],
        ));

        $created = 0;
        $granted = 0;
        $defaults = 0;
        $tenantCount = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($tenants, $systemRoles, $masters, &$created, &$granted, &$defaults, &$tenantCount): void {
            [$roles, $installed] = DB::transaction(fn (): array => $tenants->run($tenant, fn (): array => [$systemRoles->install(), $masters->install()]));
            $created += $roles['created'];
            $granted += $roles['granted'];
            $defaults += array_sum($installed);
            $tenantCount++;
        });

        $this->info("System roles: {$created} created and {$granted} Admin permissions added, across {$tenantCount} tenants.");
        $this->info("Default masters: {$defaults} units, conversions and tax rates added.");

        return self::SUCCESS;
    }

    /**
     * @return array{total: int, added: int, retired: int}
     */
    private function syncCatalogue(PermissionCatalogue $catalogue): array
    {
        $rows = [];
        foreach (['tenant' => $catalogue->tenantPermissions(), 'platform' => $catalogue->platformPermissions()] as $scope => $permissions) {
            foreach ($permissions as $key => $description) {
                $rows[$key] = [
                    'key' => $key,
                    'scope' => $scope,
                    'group' => $this->group($key),
                    'description' => $description,
                    'retired_at' => null,
                ];
            }
        }

        $known = Permission::query()->pluck('key')->all();
        $now = now();

        Permission::query()->upsert(
            array_map(fn (array $row): array => [...$row, 'created_at' => $now, 'updated_at' => $now], array_values($rows)),
            ['key'],
            ['scope', 'group', 'description', 'retired_at', 'updated_at'],
        );

        $retired = Permission::query()
            ->whereNotIn('key', array_keys($rows))
            ->whereNull('retired_at')
            ->update(['retired_at' => $now, 'updated_at' => $now]);

        return [
            'total' => count($rows),
            'added' => count(array_diff(array_keys($rows), $known)),
            'retired' => $retired,
        ];
    }

    /**
     * "items.manage" is in group "items"; "platform.tenants.manage" in "tenants".
     */
    private function group(string $key): string
    {
        $parts = explode('.', $key);

        return $parts[0] === 'platform' ? $parts[1] : $parts[0];
    }
}
