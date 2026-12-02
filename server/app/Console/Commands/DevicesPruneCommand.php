<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeviceEnrolment;
use App\Models\DeviceToken;
use Illuminate\Console\Command;

/**
 * Deletes device tokens and sign-up codes that expired more than a day ago
 * (ADR 0022). Both are platform tables of hashes; devices themselves and
 * their audit history stay.
 */
final class DevicesPruneCommand extends Command
{
    /** @var string */
    protected $signature = 'devices:prune';

    /** @var string */
    protected $description = 'Delete device tokens and sign-up codes that expired more than 24 hours ago';

    public function handle(): int
    {
        $cutoff = now()->subDay();

        $tokens = DeviceToken::query()->where('expires_at', '<', $cutoff)->delete();
        $codes = DeviceEnrolment::query()->where('expires_at', '<', $cutoff)->delete();

        $this->info("Deleted {$tokens} expired device token(s) and {$codes} expired sign-up code(s).");

        return self::SUCCESS;
    }
}
