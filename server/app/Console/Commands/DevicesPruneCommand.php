<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeviceToken;
use Illuminate\Console\Command;

/**
 * Deletes device tokens that expired more than a day ago (ADR 0022).
 * Sign-up codes are kept, used or expired, for the record: the runtime
 * user won't be able to delete them (ADR 0022 amendment).
 */
final class DevicesPruneCommand extends Command
{
    /** @var string */
    protected $signature = 'devices:prune';

    /** @var string */
    protected $description = 'Delete device tokens that expired more than 24 hours ago';

    public function handle(): int
    {
        $cutoff = now()->subDay();

        $tokens = DeviceToken::query()->where('expires_at', '<', $cutoff)->delete();
        $this->info("Deleted {$tokens} expired device token(s).");

        return self::SUCCESS;
    }
}
