<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CashierPin;
use App\Models\Tenant;
use App\Pins\PinPeppers;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * How many cashier PINs are on each pepper version, across every business
 * (ADR 0023 §2, rotation step 3). Counted per business inside its tenant
 * context: row-level security binds this command too.
 */
final class PinsPepperStatusCommand extends Command
{
    /** @var string */
    protected $signature = 'pins:pepper-status';

    /** @var string */
    protected $description = 'Count cashier PINs on each pepper version';

    public function handle(TenantContext $tenants, PinPeppers $peppers): int
    {
        $counts = [];

        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            if (! $tenant instanceof Tenant) {
                continue;
            }

            $tenants->run($tenant, function () use (&$counts): void {
                foreach (CashierPin::query()->selectRaw('pepper_version, count(*) AS pins')->groupBy('pepper_version')->get() as $row) {
                    $version = (int) $row->getAttribute('pepper_version');
                    $counts[$version] = ($counts[$version] ?? 0) + (int) $row->getAttribute('pins');
                }
            });
        }

        ksort($counts);
        $current = $peppers->current();

        $this->table(['Version', 'PINs', ''], array_map(
            fn (int $version, int $pins): array => [$version, $pins, $version === $current ? 'current' : ''],
            array_keys($counts),
            $counts,
        ));

        return self::SUCCESS;
    }
}
