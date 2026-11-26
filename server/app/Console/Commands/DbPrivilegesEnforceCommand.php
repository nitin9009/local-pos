<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Database\Privileges\PrivilegeGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Revokes whatever the cPanel group role holds on public tables, sequences and
 * functions (ADR 0016). Idempotent; runs as the owner on every deploy, right
 * after `migrate`.
 */
final class DbPrivilegesEnforceCommand extends Command
{
    /** @var string */
    protected $signature = 'db:privileges:enforce';

    /** @var string */
    protected $description = 'Revoke the cPanel group role\'s grants on tables, sequences and functions (runs as the owner)';

    public function handle(PrivilegeGuard $guard, PlatformAuditLogger $audit): int
    {
        $group = config()->string('database.cpanel_group_role');

        try {
            $removed = $guard->revokeGroupRole();
        } catch (Throwable $e) {
            $this->components->error('Could not revoke the group role\'s grants: '.$e->getMessage());

            return self::FAILURE;
        }

        if ($removed === null) {
            $this->components->info($group === ''
                ? 'No cPanel group role configured; nothing to revoke.'
                : "Group role [{$group}] does not exist; nothing to revoke.");

            return self::SUCCESS;
        }

        if ($removed > 0) {
            Log::warning('Revoked grants from the cPanel group role', ['role' => $group, 'grants_removed' => $removed]);
            $audit->record('database.privileges.revoked', Actor::system(), null, null, null, [
                'role' => $group,
                'grants_removed' => $removed,
            ]);
            $this->components->warn("Revoked {$removed} grant(s) from group role [{$group}].");

            return self::SUCCESS;
        }

        $this->components->info("Group role [{$group}] holds no grants on public objects.");

        return self::SUCCESS;
    }
}
