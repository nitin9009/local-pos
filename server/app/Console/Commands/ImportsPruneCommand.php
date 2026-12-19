<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Imports\Imports;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Expires import checks never confirmed within a day, and clears the
 * contact details a parties file carried a week after it finishes (ADR
 * 0033), business by business: row-level security binds this command too.
 */
final class ImportsPruneCommand extends Command
{
    /** @var string */
    protected $signature = 'imports:prune';

    /** @var string */
    protected $description = 'Expire unconfirmed import checks and clear finished imports\' details';

    public function handle(TenantContext $tenants, Imports $imports): int
    {
        $changed = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $changed += $tenants->run($tenant, fn (): int => $imports->prune());
        }

        $this->info("Pruned {$changed} import(s).");

        return self::SUCCESS;
    }
}
