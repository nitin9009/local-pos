<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Actor;
use App\Tax\HsnImport;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Loads the HSN/SAC master (ADR 0026 §5): see docs/runbooks/hsn-import.md.
 * Runs as the owner role; every run is one transaction, recorded in the
 * platform audit chain. --dry-run reports the counts and writes nothing.
 * --if-changed skips the run, writing nothing and no audit entry, when the
 * last run used the same files (the deploy runs it with the bundled master
 * in server/database/data/hsn).
 */
final class HsnImportCommand extends Command
{
    protected $signature = 'hsn:import
        {files* : CSV files saved from the master\'s HSN_MSTR and SAC_MSTR sheets}
        {--rates= : CSV of suggested rates: code, rate, source, effective_from}
        {--dry-run : Report what would change, and write nothing}
        {--if-changed : Skip, writing nothing, when the last import used the same files}';

    protected $description = 'Import the HSN/SAC master and suggested rates into hsn_codes, as the owner role';

    public function handle(HsnImport $import): int
    {
        /** @var list<string> $files */
        $files = array_values(array_map('strval', (array) $this->argument('files')));
        $rates = $this->option('rates');
        $dryRun = (bool) $this->option('dry-run');

        if (config('database.connections.'.HsnImport::CONNECTION.'.username') === null) {
            $this->error('DB_OWNER_USERNAME is not set: hsn:import runs as the owner role.');

            return self::FAILURE;
        }

        try {
            if ($this->option('if-changed') && $import->alreadyImported($files, is_string($rates) && $rates !== '' ? $rates : null)) {
                $this->info('Skipped: the last import used these same files (matching SHA-256), so nothing would change.');

                return self::SUCCESS;
            }

            $counts = $import->run($files, is_string($rates) && $rates !== '' ? $rates : null, Actor::system(), $dryRun);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s%d added, %d changed, %d retired, %d unchanged; %d codes in use have a suggested rate.',
            $dryRun ? 'Dry run, nothing written: ' : '',
            $counts['added'],
            $counts['changed'],
            $counts['retired'],
            $counts['unchanged'],
            $counts['suggestions'],
        ));

        return self::SUCCESS;
    }
}
