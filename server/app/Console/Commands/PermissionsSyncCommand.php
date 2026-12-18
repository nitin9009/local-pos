<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Accounting\CompanyBooks;
use App\Audit\Actor;
use App\Authorization\PermissionCatalogue;
use App\Authorization\SystemRoles;
use App\Masters\DefaultMasters;
use App\Models\Membership;
use App\Models\Permission;
use App\Models\Tenant;
use App\Platform\Tenants\TenantService;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copies the permission catalogue from config/permissions.php into the
 * permissions table, then installs any missing system role, and any missing
 * default unit, conversion and tax rate (ADR 0026), in every tenant
 * (ADR 0018), any missing account and financial year in every company
 * (ADR 0031), and notes each tenant's owner for the Tenants page where it
 * is missing (ADR 0027 amendment). Idempotent upserts, never deletes: a key that left the
 * catalogue is retired. Runs on every deploy, after migrations, and in CI.
 */
final class PermissionsSyncCommand extends Command
{
    protected $signature = 'permissions:sync';

    protected $description = 'Sync the permission catalogue; install missing system roles and default masters in every tenant';

    public function handle(PermissionCatalogue $catalogue, SystemRoles $systemRoles, DefaultMasters $masters, CompanyBooks $books, TenantContext $tenants, TenantService $tenantService): int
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
        $owners = 0;
        $accounts = 0;

        Tenant::query()->orderBy('id')->each(function (Tenant $tenant) use ($tenants, $systemRoles, $masters, $books, $tenantService, &$created, &$granted, &$defaults, &$tenantCount, &$owners, &$accounts): void {
            [$roles, $installed, $added] = DB::transaction(fn (): array => $tenants->run($tenant, fn (): array => [$systemRoles->install(), $masters->install(), $books->prepareAll()]));

            if ($tenant->getAttribute('owner_user_id') === null) {
                $owner = $tenants->run($tenant, fn (): ?Membership => Membership::query()->where('is_owner', true)->first());

                if ($owner !== null) {
                    $tenantService->recordOwner($tenant, $owner->user_id, Actor::system());
                    $owners++;
                }
            }

            $created += $roles['created'];
            $granted += $roles['granted'];
            $defaults += array_sum($installed);
            $accounts += $added;
            $tenantCount++;
        });

        $this->info("System roles: {$created} created and {$granted} Admin permissions added, across {$tenantCount} tenants.");
        $this->info("Default masters: {$defaults} units, conversions and tax rates added.");
        $this->info("Books: {$accounts} account groups, accounts and financial years added.");
        $this->info("Owners noted for the Tenants page: {$owners}.");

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
