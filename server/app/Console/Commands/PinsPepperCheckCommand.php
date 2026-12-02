<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Pins\PinPeppers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Checks the cashier PIN peppers before a release goes live (ADR 0023 §2).
 * Fails when:
 *  - the current pepper (PIN_PEPPER_VERSION) is missing or shorter than 32
 *    bytes;
 *  - a pepper in .env no longer matches the check value recorded for its
 *    version, which means it was retyped or regenerated.
 * A version seen for the first time is recorded. A recorded version that
 * is no longer in .env is reported, not failed: removing a retired pepper
 * is a step of the rotation, after its PINs were reset.
 */
final class PinsPepperCheckCommand extends Command
{
    /** @var string */
    protected $signature = 'pins:pepper-check';

    /** @var string */
    protected $description = 'Check the cashier PIN peppers in .env against the recorded check values';

    public function handle(PinPeppers $peppers, PlatformAuditLogger $audit): int
    {
        $current = $peppers->current();

        if (! $peppers->hasCurrent()) {
            $this->error("PIN_PEPPER_V{$current} is missing or shorter than 32 bytes. Set it in the shared .env (docs/runbooks/deploy.md).");

            return self::FAILURE;
        }

        /** @var array<int, string> $recorded */
        $recorded = DB::table('pin_peppers')->pluck('check_hash', 'version')->mapWithKeys(fn (mixed $hash, mixed $version): array => [(int) $version => (string) $hash])->all();
        $failed = false;

        foreach ($peppers->configuredVersions() as $version) {
            $pepper = $peppers->pepper($version);

            if ($pepper === null) {
                $this->error("PIN_PEPPER_V{$version} is shorter than 32 bytes.");
                $failed = true;

                continue;
            }

            $check = PinPeppers::checkValue($pepper);

            if (! isset($recorded[$version])) {
                DB::table('pin_peppers')->insert(['version' => $version, 'check_hash' => $check, 'created_at' => now()]);
                $audit->record('pins.pepper_recorded', Actor::system(), null, null, null, ['version' => $version]);
                $this->info("Recorded PIN pepper version {$version}.");

                continue;
            }

            if (! hash_equals($recorded[$version], $check)) {
                $this->error("PIN_PEPPER_V{$version} doesn't match the pepper first recorded for version {$version}. Restore the original value; every PIN made with it depends on it.");
                $failed = true;
            }
        }

        foreach (array_diff(array_keys($recorded), $peppers->configuredVersions()) as $missing) {
            $this->warn("PIN pepper version {$missing} is recorded but no longer in .env: PINs still on it fail until they are reset.");
        }

        if ($failed) {
            return self::FAILURE;
        }

        $this->info("PIN peppers match. Current version: {$current}.");

        return self::SUCCESS;
    }
}
