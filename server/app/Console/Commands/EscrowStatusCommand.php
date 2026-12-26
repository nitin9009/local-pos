<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Devices\EscrowKeys;
use App\Models\Device;
use App\Models\DeviceKeyEscrow;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * The offline key escrow at a glance (ADR 0047 §7, runbook
 * counter-key-escrow.md): whether the configured keys are sound, and which
 * active devices the server holds a blob for on the current key. Read
 * only; it never prints a blob. Counted per business inside its tenant
 * context: row-level security binds this command too.
 */
final class EscrowStatusCommand extends Command
{
    /** @var string */
    protected $signature = 'escrow:status';

    /** @var string */
    protected $description = 'Check the escrow keys and list active devices with and without a key escrow';

    public function handle(TenantContext $tenants, EscrowKeys $keys): int
    {
        $problems = $keys->problems();

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        $current = $keys->current();

        if ($current === null) {
            $this->warn('No escrow key is in place yet: devices keep their blobs until a pull names one.');
        } else {
            $this->info("Current escrow key: {$current}, fingerprint ".($keys->all()[$current] ?? '?').'.');
        }

        $rows = [];

        foreach (Tenant::query()->orderBy('name')->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenants->run($tenant, function () use ($tenant, $current, &$rows): void {
                $devices = Device::query()
                    ->where('status', Device::STATUS_ACTIVE)
                    ->orderBy('name')
                    ->orderBy('id')
                    ->get(['id', 'name']);

                // One query for the business: each device's keys held on the current key.
                $held = [];

                if ($current !== null && $devices->isNotEmpty()) {
                    foreach (DeviceKeyEscrow::query()
                        ->where('escrow_key_id', $current)
                        ->whereIn('device_id', $devices->pluck('id')->all())
                        ->selectRaw('device_id, count(*) AS held, max(created_at) AS newest')
                        ->groupBy('device_id')
                        ->get() as $row) {
                        $held[(string) $row->getAttribute('device_id')] = [(int) $row->getAttribute('held'), (string) $row->getAttribute('newest')];
                    }
                }

                foreach ($devices as $device) {
                    [$count, $newest] = $held[$device->id] ?? [0, ''];
                    $rows[] = [$tenant->name, $device->name, $device->id, $count === 0 ? 'no' : "yes ({$count})", $newest];
                }
            });
        }

        if ($rows === []) {
            $this->line('No active devices.');
        } else {
            $this->table(['Business', 'Device', 'Device ID', 'Held on the current key', 'Newest'], $rows);
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
