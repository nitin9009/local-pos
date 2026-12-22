<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\Device;
use Illuminate\Database\DatabaseManager;

/**
 * Where a counter resends from (ADR 0039 §11): the highest sequence number
 * up to which the server has every entry of the device, received or held.
 *
 * Every push and pull answers it. A counter that has sent beyond it
 * resends from the next one; what the server already has gets the same
 * answers as before, so a resend never stores anything twice. That covers
 * a database restored to an earlier point, and entries skipped on the way
 * (a jump), which a highest-received number would hide.
 *
 * Kept on the device and walked forward over the entries, never back: an
 * empty or stale value is only ever too low, and the walk corrects it.
 */
final readonly class AcceptedThrough
{
    /** Sequence numbers read per step of the walk. */
    private const STEP = 500;

    public function __construct(private DatabaseManager $db) {}

    /**
     * Walks the device's value forward and saves it; the device's row is
     * locked, so two pushes from one device take turns.
     */
    public function settle(Device $device): int
    {
        return $this->db->connection()->transaction(function () use ($device): int {
            $from = Device::query()->whereKey($device->id)->lockForUpdate()->value('sync_accepted_through');
            $from = is_numeric($from) ? (int) $from : null;
            $through = $this->walk($device, $from ?? 0);

            if ($through !== $from) {
                // Without touching updated_at: this isn't a change to the device.
                Device::query()->whereKey($device->id)->toBase()->update(['sync_accepted_through' => $through]);
            }

            return $through;
        });
    }

    private function walk(Device $device, int $through): int
    {
        do {
            $seqs = $this->db->connection()->table(function ($query) use ($device, $through): void {
                $query->from('sync_entries')->select('seq')->where('device_id', $device->id)->where('seq', '>', $through)
                    ->union($this->db->connection()->table('sync_held_entries')->select('seq')->where('device_id', $device->id)->where('seq', '>', $through));
            }, 'received')
                ->orderBy('seq')
                ->limit(self::STEP)
                ->pluck('seq');

            $moved = false;

            foreach ($seqs as $seq) {
                if ((int) $seq !== $through + 1) {
                    return $through;
                }

                $through++;
                $moved = true;
            }
        } while ($moved && $seqs->count() === self::STEP);

        return $through;
    }
}
