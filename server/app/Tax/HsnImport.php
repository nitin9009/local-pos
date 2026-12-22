<?php

declare(strict_types=1);

namespace App\Tax;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use RuntimeException;

/**
 * Loads the official HSN/SAC master into hsn_codes (ADR 0026 §5), as the
 * owner role: the runtime user may only read the table.
 *
 * Input is CSV, saved from the master spreadsheet the GST portal publishes
 * (one file per sheet, HSN_MSTR and SAC_MSTR), with a header row naming
 * the code and description columns. Spreadsheets drop leading zeros, so an
 * odd-length code gets one back ("101" is 0101). Codes starting 99 are SAC.
 *
 * Idempotent: a run with the same files changes nothing. A code that is no
 * longer in the files is retired (only for the kinds the run includes), and
 * comes back if it reappears. Nothing is deleted. Suggested rates come only
 * from a separate rates file (code, rate, source, effective_from), dated
 * on or after 22 Sep 2025; with one, codes it doesn't list lose their
 * suggestion. Every run is one transaction, recorded in the platform audit
 * chain with each file's SHA-256 and the counts.
 */
final readonly class HsnImport
{
    public const CONNECTION = 'pgsql_owner';

    public const SLABS_FROM = '2025-09-22';

    private const MAX_BYTES = 50 * 1024 * 1024;

    /** Every row written has these columns in this order: upsert takes the order from the first. */
    private const COLUMNS = ['code', 'kind', 'description', 'chapter', 'heading', 'subheading', 'suggested_rate', 'rate_source', 'rate_effective_from', 'retired_at', 'created_at', 'updated_at'];

    private const CODE_HEADERS = ['hsn_cd', 'sac_cd', 'hsn_code', 'sac_code', 'hsn code', 'sac code', 'hsn', 'sac', 'code'];

    public function __construct(
        private DatabaseManager $db,
        private PlatformAuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $files  master CSVs
     * @return array{added: int, changed: int, retired: int, suggestions: int, unchanged: int}
     *
     * @throws InvalidArgumentException naming the file and line of the first problems
     */
    public function run(array $files, ?string $ratesFile, Actor $actor, bool $dryRun = false): array
    {
        if ($files === []) {
            throw new InvalidArgumentException('Give at least one master file.');
        }

        $master = [];
        $kinds = [];
        $sources = [];

        foreach ($files as $file) {
            $sources[] = ['file' => basename($file), 'sha256' => $this->checksum($file)];

            foreach ($this->masterRows($file) as $code => $description) {
                // PHP turns numeric string keys ("6109") into ints: cast them back.
                $code = (string) $code;
                $master[$code] = $description;
                $kinds[self::kindOf($code)] = true;
            }
        }

        $rates = null;
        if ($ratesFile !== null) {
            $sources[] = ['file' => basename($ratesFile), 'sha256' => $this->checksum($ratesFile), 'rates' => true];
            $rates = $this->rateRows($ratesFile);
        }

        $connection = $this->db->connection(self::CONNECTION);

        $counts = ['added' => 0, 'changed' => 0, 'retired' => 0, 'suggestions' => 0, 'unchanged' => 0];

        $connection->transaction(function () use ($connection, $master, $kinds, $rates, $sources, $actor, $dryRun, &$counts): void {
            $existing = [];
            foreach ($connection->table('hsn_codes')->lockForUpdate()->get() as $row) {
                $existing[(string) $row->code] = (array) $row;
            }

            if ($rates !== null) {
                $known = $master + array_map(fn (array $row): string => (string) $row['description'], $existing);
                $unknown = array_diff(array_keys($rates), array_keys($known));

                if ($unknown !== []) {
                    throw new InvalidArgumentException('The rates file names codes that aren\'t in the master: '.implode(', ', array_slice($unknown, 0, 10)).'.');
                }
            }

            $now = CarbonImmutable::now();
            $upserts = [];

            foreach ($master as $code => $description) {
                $old = $existing[$code] ?? null;
                $row = [
                    'code' => (string) $code,
                    'kind' => self::kindOf((string) $code),
                    'description' => $description,
                    'chapter' => substr((string) $code, 0, 2),
                    'heading' => strlen((string) $code) >= 4 ? substr((string) $code, 0, 4) : null,
                    'subheading' => strlen((string) $code) >= 6 ? substr((string) $code, 0, 6) : null,
                    ...$this->suggestion($rates, (string) $code, $old),
                    'retired_at' => null,
                    'updated_at' => $now,
                    'created_at' => $old['created_at'] ?? $now,
                ];

                if ($row['suggested_rate'] !== null) {
                    $counts['suggestions']++;
                }

                if ($old === null) {
                    $counts['added']++;
                    $upserts[] = self::ordered($row);
                } elseif ($this->differs($old, $row)) {
                    $counts['changed']++;
                    $upserts[] = self::ordered($row);
                } else {
                    $counts['unchanged']++;
                }
            }

            // Codes of the kinds in this run that left the master: retired.
            // Codes outside the run keep their suggestion unless a rates file is given.
            $retire = [];
            foreach ($existing as $code => $old) {
                $code = (string) $code;

                if (isset($master[$code])) {
                    continue;
                }

                $suggestion = $this->suggestion($rates, $code, $old);
                $leaving = isset($kinds[$old['kind']]) && $old['retired_at'] === null;

                if ($leaving) {
                    $retire[] = $code;
                    $counts['retired']++;
                } elseif ($this->differs($old, [...$old, ...$suggestion])) {
                    $counts['changed']++;
                    $upserts[] = self::ordered([...$old, ...$suggestion, 'updated_at' => $now]);
                }

                if ($suggestion['suggested_rate'] !== null && $old['retired_at'] === null && ! $leaving) {
                    $counts['suggestions']++;
                }
            }

            if ($dryRun) {
                return;
            }

            foreach (array_chunk($upserts, 500) as $chunk) {
                $connection->table('hsn_codes')->upsert($chunk, ['code'], [
                    'kind', 'description', 'chapter', 'heading', 'subheading',
                    'suggested_rate', 'rate_source', 'rate_effective_from', 'retired_at', 'updated_at',
                ]);
            }

            foreach (array_chunk($retire, 500) as $chunk) {
                $connection->table('hsn_codes')->whereIn('code', $chunk)->update(['retired_at' => $now, 'updated_at' => $now]);
            }

            $this->audit->record('hsn.imported', $actor, null, null, null, [
                'added' => $counts['added'],
                'changed' => $counts['changed'],
                'retired' => $counts['retired'],
                'suggestions' => $counts['suggestions'],
            ], ['files' => $sources], self::CONNECTION);
        });

        return $counts;
    }

    /**
     * Whether the last recorded run used exactly these files: the same
     * names and SHA-256s, in any order, and a rates file only if it had
     * one. The deploy uses it (hsn:import --if-changed) to skip a run that
     * would change nothing, and to write no audit entry for it.
     *
     * @param  list<string>  $files  master CSVs
     */
    public function alreadyImported(array $files, ?string $ratesFile): bool
    {
        $sources = array_map(fn (string $file): array => ['file' => basename($file), 'sha256' => $this->checksum($file)], $files);

        if ($ratesFile !== null) {
            $sources[] = ['file' => basename($ratesFile), 'sha256' => $this->checksum($ratesFile), 'rates' => true];
        }

        $last = $this->db->connection(self::CONNECTION)->table('platform_audit_log')
            ->where('action', 'hsn.imported')
            ->orderByDesc('seq')
            ->value('context');

        $recorded = is_string($last) ? json_decode($last, true) : null;
        $previous = is_array($recorded) && is_array($recorded['files'] ?? null) ? $recorded['files'] : null;

        if ($previous === null) {
            return false;
        }

        $key = fn (mixed $source): string => is_array($source)
            ? implode('|', [(string) ($source['file'] ?? ''), (string) ($source['sha256'] ?? ''), ($source['rates'] ?? false) === true ? 'rates' : 'master'])
            : '';
        $now = array_map($key, $sources);
        $then = array_map($key, $previous);
        sort($now);
        sort($then);

        return $now === $then;
    }

    /** "101" from a spreadsheet is 0101; codes have 2, 4, 6 or 8 digits. */
    public static function normaliseCode(string $raw): ?string
    {
        $code = preg_replace('/\s+/', '', trim($raw)) ?? '';

        if (preg_match('/^[0-9]{1,8}$/', $code) !== 1) {
            return null;
        }

        if (strlen($code) % 2 === 1) {
            $code = '0'.$code;
        }

        return preg_match('/^[0-9]{2}([0-9]{2}){0,3}$/', $code) === 1 ? $code : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function ordered(array $row): array
    {
        $ordered = [];
        foreach (self::COLUMNS as $column) {
            $ordered[$column] = $row[$column] ?? null;
        }

        return $ordered;
    }

    public static function kindOf(string $code): string
    {
        return str_starts_with($code, '99') ? 'sac' : 'hsn';
    }

    /**
     * @return array<array-key, string> code => description (numeric codes become int keys)
     */
    private function masterRows(string $file): array
    {
        $rows = [];
        $problems = [];

        foreach ($this->csv($file) as [$line, $record]) {
            $raw = (string) ($record['code'] ?? '');
            $description = trim((string) preg_replace('/\s+/u', ' ', (string) ($record['description'] ?? '')));
            $code = self::normaliseCode($raw);

            if ($code === null || $description === '') {
                $problems[] = "line {$line}";

                continue;
            }

            $rows[$code] = mb_substr($description, 0, 2000);
        }

        $this->failOn($file, $problems);

        if ($rows === []) {
            throw new InvalidArgumentException(basename($file).': no codes found.');
        }

        return $rows;
    }

    /**
     * @return array<array-key, array{rate: string, source: string, effective_from: string}>
     */
    private function rateRows(string $file): array
    {
        $rows = [];
        $problems = [];

        foreach ($this->csv($file, ['rate', 'source', 'effective_from']) as [$line, $record]) {
            $code = self::normaliseCode((string) ($record['code'] ?? ''));
            $rate = Decimal::parse(rtrim(trim((string) ($record['rate'] ?? '')), '%'), 3, 4);
            $source = trim((string) ($record['source'] ?? ''));
            $from = trim((string) ($record['effective_from'] ?? ''));
            $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1
                && checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4));

            if ($code === null || $rate === null || Decimal::compare($rate, '100') > 0 || $source === '' || mb_strlen($source) > 200 || ! $validDate || $from < self::SLABS_FROM) {
                $problems[] = "line {$line}";

                continue;
            }

            $rows[$code] = ['rate' => $rate, 'source' => $source, 'effective_from' => $from];
        }

        $this->failOn($file, $problems);

        return $rows;
    }

    /**
     * Rows of a CSV file, keyed by column: "code", "description" and any
     * $extra columns, from the header row.
     *
     * @param  list<string>  $extra
     * @return \Generator<int, array{0: int, 1: array<string, string>}>
     */
    private function csv(string $file, array $extra = []): \Generator
    {
        $handle = fopen($file, 'rb') ?: throw new RuntimeException("Can't open {$file}.");

        try {
            $header = fgetcsv($handle, escape: '');

            if (! is_array($header)) {
                throw new InvalidArgumentException(basename($file).': the file is empty.');
            }

            $columns = [];
            foreach ($header as $index => $name) {
                $name = strtolower(trim(str_replace("\u{FEFF}", '', (string) $name)));

                if (! isset($columns['code']) && in_array($name, self::CODE_HEADERS, true)) {
                    $columns['code'] = $index;
                } elseif (! isset($columns['description']) && str_contains($name, 'desc')) {
                    $columns['description'] = $index;
                } elseif (in_array($name, $extra, true)) {
                    $columns[$name] = $index;
                }
            }

            foreach (['code', ...($extra === [] ? ['description'] : $extra)] as $required) {
                if (! isset($columns[$required])) {
                    throw new InvalidArgumentException(basename($file).": no \"{$required}\" column in the header row.");
                }
            }

            $line = 1;
            while (($fields = fgetcsv($handle, escape: '')) !== false) {
                $line++;

                if ($fields === [null] || $fields === ['']) {
                    continue;
                }

                $record = [];
                foreach ($columns as $name => $index) {
                    $record[$name] = (string) ($fields[$index] ?? '');
                }

                yield [$line, $record];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<string>  $problems
     */
    private function failOn(string $file, array $problems): void
    {
        if ($problems !== []) {
            throw new InvalidArgumentException(sprintf(
                '%s: %d rows have no valid code, description or rate (%s%s). Nothing was imported.',
                basename($file),
                count($problems),
                implode(', ', array_slice($problems, 0, 10)),
                count($problems) > 10 ? ', …' : '',
            ));
        }
    }

    private function checksum(string $file): string
    {
        if (! is_file($file) || ! is_readable($file)) {
            throw new InvalidArgumentException("Can't read {$file}.");
        }

        if ((int) filesize($file) > self::MAX_BYTES) {
            throw new InvalidArgumentException(basename($file).' is larger than 50 MB.');
        }

        return (string) hash_file('sha256', $file);
    }

    /**
     * The suggestion columns for $code: from the rates file when given,
     * otherwise as they were.
     *
     * @param  array<array-key, array{rate: string, source: string, effective_from: string}>|null  $rates
     * @param  array<string, mixed>|null  $old
     * @return array{suggested_rate: string|null, rate_source: string|null, rate_effective_from: string|null}
     */
    private function suggestion(?array $rates, string $code, ?array $old): array
    {
        if ($rates === null) {
            return [
                'suggested_rate' => isset($old['suggested_rate']) ? Decimal::trim((string) $old['suggested_rate']) : null,
                'rate_source' => isset($old['rate_source']) ? (string) $old['rate_source'] : null,
                'rate_effective_from' => isset($old['rate_effective_from']) ? substr((string) $old['rate_effective_from'], 0, 10) : null,
            ];
        }

        $rate = $rates[$code] ?? null;

        return [
            'suggested_rate' => $rate['rate'] ?? null,
            'rate_source' => $rate['source'] ?? null,
            'rate_effective_from' => $rate['effective_from'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function differs(array $old, array $new): bool
    {
        $rate = fn (mixed $value): ?string => $value === null ? null : Decimal::trim((string) $value);
        $date = fn (mixed $value): ?string => $value === null ? null : substr((string) $value, 0, 10);

        return (string) $old['description'] !== (string) $new['description']
            || $old['kind'] !== $new['kind']
            || $old['retired_at'] !== $new['retired_at']
            || $rate($old['suggested_rate']) !== $rate($new['suggested_rate'])
            || ($old['rate_source'] ?? null) !== ($new['rate_source'] ?? null)
            || $date($old['rate_effective_from']) !== $date($new['rate_effective_from']);
    }
}
