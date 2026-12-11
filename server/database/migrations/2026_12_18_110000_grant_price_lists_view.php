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
 * The new permission price_lists.view (ADR 0030 §6), in every business
 * that exists already:
 *
 *  1. every role holding price_lists.manage gets it (a manage key includes
 *     its view key, ADR 0026 amendment);
 *  2. the built-in Manager, Accountant and Inventory staff roles get it
 *     where the business hasn't edited them: no `role.updated` entry in
 *     its audit chain. A new business gets it from config/permissions.php.
 *
 * permissions:sync runs after the migrations, and the grants reference the
 * key, so the key's row is added here exactly as the sync writes it.
 *
 * Each role changed gets one `role.permissions_granted` entry, as the
 * system actor. Runs per business inside TenantContext::run, because FORCE
 * row-level security binds the owner too. Only adds rows, and the previous
 * release ignores a key it doesn't know (expand-only); idempotent.
 */
return new class extends Migration
{
    private const KEY = 'price_lists.view';

    private const MANAGE = 'price_lists.manage';

    private const UNEDITED_DEFAULTS = ['manager', 'accountant', 'inventory'];

    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'key' => self::KEY,
            'scope' => 'tenant',
            'group' => 'price_lists',
            'description' => 'See price lists',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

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
                    $unedited = in_array($role->system_key, self::UNEDITED_DEFAULTS, true) && ! in_array($role->id, $edited, true);

                    if (in_array(self::KEY, $held, true) || (! $unedited && ! in_array(self::MANAGE, $held, true))) {
                        continue;
                    }

                    RolePermissions::insert($role, [self::KEY]);
                    $audit->record('role.permissions_granted', $role, null, ['permissions' => [self::KEY]], [
                        'reason' => 'Price lists are new (ADR 0030).',
                    ], Actor::system());
                }
            });
        }
    }

    public function down(): void
    {
        // Expand-only: the key stays. Permissions are removed only through
        // RoleService, which audits it.
    }
};
