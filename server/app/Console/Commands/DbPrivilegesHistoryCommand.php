<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The privilege drift windows db:privileges:check --repair recorded in the
 * platform audit chain (ADR 0021 amendment of 19 Dec 2026), newest first:
 * the last clean check before each, when it was found and repaired (UTC),
 * and the rights that came back by kind. For the host: the times their
 * grant synchronisation ran. laravel.log has the same lines, but rotates.
 */
final class DbPrivilegesHistoryCommand extends Command
{
    /** @var string */
    protected $signature = 'db:privileges:history
        {--limit=30 : How many windows to show}';

    /** @var string */
    protected $description = 'List the recorded privilege drift windows (UTC) and the rights that came back';

    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));

        $entries = DB::table('platform_audit_log')
            ->whereIn('action', ['database.privileges.repaired', 'database.privileges.repair_incomplete'])
            ->orderByDesc('seq')
            ->limit($limit)
            ->get(['occurred_at', 'action', 'new_values']);

        if ($entries->isEmpty()) {
            $this->components->info('No privilege drift has been recorded.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($entries as $entry) {
            $values = is_string($entry->new_values) ? json_decode($entry->new_values, true) : null;
            $values = is_array($values) ? $values : [];
            $rights = is_array($values['rights'] ?? null) ? $values['rights'] : [];
            ksort($rights);

            $rows[] = [
                self::utc($values['clean_at'] ?? null),
                self::utc($values['detected_at'] ?? null),
                // Entries from before this record have only their own time.
                self::utc($values['repaired_at'] ?? $entry->occurred_at),
                $rights === [] ? '—' : implode(', ', array_map(
                    fn (int|string $kind, mixed $count): string => $kind.' ('.(is_int($count) ? $count : 0).')',
                    array_keys($rights),
                    $rights,
                )),
                match (true) {
                    $entry->action === 'database.privileges.repair_incomplete' => 'not fixed',
                    ($values['known_recurrence'] ?? null) === true => 'known',
                    ! array_key_exists('known_recurrence', $values) => '—',
                    default => 'new',
                },
            ];
        }

        $this->table(['Last clean check', 'Found', 'Repaired', 'Rights that came back (tables)', 'Kind'], $rows);

        return self::SUCCESS;
    }

    private static function utc(mixed $at): string
    {
        if (! is_string($at) || $at === '') {
            return '—';
        }

        return CarbonImmutable::parse($at)->utc()->format('Y-m-d H:i:s').' UTC';
    }
}
