<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Device;
use Carbon\CarbonImmutable;

/**
 * When a counter last pushed and pulled, and what it reports of its
 * outbox each time (ADR 0039): how many entries wait, and when its oldest
 * unsent bill was made, by its own clock. The Devices page warns when
 * that is over an hour old, and again over a day.
 */
final class OutboxReports
{
    public const PUSH = 'push';

    public const PULL = 'pull';

    public static function record(Device $device, string $when, ?int $count, ?CarbonImmutable $oldestAt): void
    {
        $now = CarbonImmutable::now();
        $values = [$when === self::PUSH ? 'sync_last_push_at' : 'sync_last_pull_at' => $now];

        if ($count !== null) {
            $values += ['outbox_count' => $count, 'outbox_oldest_at' => $count === 0 ? null : PushBatch::stored($oldestAt), 'outbox_reported_at' => $now];
        }

        // Without touching updated_at: this isn't a change to the device.
        Device::query()->whereKey($device->id)->toBase()->update($values);
    }
}
