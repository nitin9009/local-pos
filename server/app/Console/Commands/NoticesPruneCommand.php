<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Notice;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Deletes notices older than 90 days (ADR 0023 amendment), business by
 * business: row-level security binds this command too.
 */
final class NoticesPruneCommand extends Command
{
    public const KEEP_DAYS = 90;

    /** @var string */
    protected $signature = 'notices:prune';

    /** @var string */
    protected $description = 'Delete in-app notices older than 90 days';

    public function handle(TenantContext $tenants): int
    {
        $cutoff = now()->subDays(self::KEEP_DAYS);
        $deleted = 0;

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $deleted += $tenants->run($tenant, fn (): int => (int) Notice::query()->where('created_at', '<', $cutoff)->delete());
        }

        $this->info("Deleted {$deleted} notice(s) older than ".self::KEEP_DAYS.' days.');

        return self::SUCCESS;
    }
}
