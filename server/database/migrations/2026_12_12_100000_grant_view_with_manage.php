<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Authorization\RolePermissions;
use App\Models\Role;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A manage key includes its view key (ADR 0026 amendment), in every business.
 *
 *  1. Every role holding X.manage gets X.view, for each pair below.
 *  2. The built-in Manager, Accountant and Inventory staff roles get
 *     taxes.view and units.view where the business hasn't edited them: no
 *     `role.updated` entry in its audit chain. Roles made since PR-11a
 *     already have them.
 *
 * Each role changed gets one `role.permissions_granted` entry, as the system
 * actor. Runs per business inside TenantContext::run, because FORCE row-level
 * security binds the owner too. Only adds rows: the previous release reads
 * them as ordinary permissions (expand-only), and it is idempotent.
 *
 * The pairs and roles are a snapshot, so later catalogue changes don't change
 * what this migration did.
 */
return new class extends Migration
{
    private const PAIRS = [
        'users.manage' => 'users.view',
        'roles.manage' => 'roles.view',
        'companies.manage' => 'companies.view',
        'settings.manage' => 'settings.view',
        'items.manage' => 'items.view',
        'parties.manage' => 'parties.view',
        'taxes.manage' => 'taxes.view',
        'units.manage' => 'units.view',
        'accounts.manage' => 'accounts.view',
    ];

    private const UNEDITED_DEFAULTS = ['manager', 'accountant', 'inventory'];

    private const MASTER_VIEWS = ['taxes.view', 'units.view'];

    public function up(): void
    {
        $context = app(TenantContext::class);
        $audit = app(AuditLogger::class);

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $context->run($tenant, function () use ($audit): void {
                $edited = DB::table('audit_log')
                    ->where('action', 'role.updated')
                    ->where('subject_type', 'role')
                    ->pluck('subject_id')
                    ->all();

                foreach (Role::query()->with('permissions')->orderBy('id')->get() as $role) {
                    $held = $role->permissionKeys();
                    $add = [];

                    foreach (self::PAIRS as $manage => $view) {
                        if (in_array($manage, $held, true)) {
                            $add[] = $view;
                        }
                    }

                    if (in_array($role->system_key, self::UNEDITED_DEFAULTS, true) && ! in_array($role->id, $edited, true)) {
                        $add = [...$add, ...self::MASTER_VIEWS];
                    }

                    $add = array_values(array_diff(array_unique($add), $held));

                    if ($add === []) {
                        continue;
                    }

                    RolePermissions::insert($role, $add);
                    $audit->record('role.permissions_granted', $role, null, ['permissions' => $add], [
                        'reason' => 'A manage key includes its view key (ADR 0026 amendment).',
                    ], Actor::system());
                }
            });
        }
    }

    public function down(): void
    {
        // Expand-only: the keys stay. Permissions are removed only through
        // RoleService, which audits it.
    }
};
