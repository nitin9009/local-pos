<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\SupportAccess\SupportAccess;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Marks support requests, sessions and write access whose time is up
 * (ADR 0024 §4), business by business: row-level security binds this
 * command too. Each is audited; the owner is told when a session ends.
 */
final class SupportExpireCommand extends Command
{
    /** @var string */
    protected $signature = 'support:expire';

    /** @var string */
    protected $description = 'Expire support access whose time is up';

    public function handle(TenantContext $tenants, SupportAccess $support): int
    {
        $marked = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $marked += $tenants->run($tenant, fn (): int => $support->expireDue());
        }

        $this->info("Expired {$marked} support request(s), session(s) or write access.");

        return self::SUCCESS;
    }
}
