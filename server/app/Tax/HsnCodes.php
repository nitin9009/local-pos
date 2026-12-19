<?php

declare(strict_types=1);

namespace App\Tax;

use App\Support\Decimal;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * Reads the HSN/SAC library (ADR 0026 §5). Lookups are `=` on the stored
 * chapter, heading and subheading, so they use an index. A suggested rate
 * is only ever offered, with its source and date; nothing applies it.
 *
 * @phpstan-type HsnRow array{code: string, kind: string, description: string, retired: bool}
 * @phpstan-type Suggestion array{code: string, rate: string, source: string, effective_from: string}
 */
final readonly class HsnCodes
{
    public function __construct(
        private DatabaseManager $db,
        private ?string $connection = null,
    ) {}

    /**
     * One code, retired or not.
     *
     * @return HsnRow|null
     */
    public function find(string $code): ?array
    {
        $code = HsnImport::normaliseCode($code);

        if ($code === null) {
            return null;
        }

        $row = $this->table()->where('code', $code)->first(['code', 'kind', 'description', 'retired_at']);

        return $row === null ? null : self::row($row);
    }

    /**
     * Codes in use under a 2-, 4-, 6- or 8-digit prefix, in code order.
     *
     * @return list<HsnRow>
     */
    public function under(string $prefix, int $limit = 50): array
    {
        $prefix = HsnImport::normaliseCode($prefix);

        if ($prefix === null) {
            return [];
        }

        $column = match (strlen($prefix)) {
            2 => 'chapter',
            4 => 'heading',
            6 => 'subheading',
            default => 'code',
        };

        return array_values($this->table()
            ->where($column, $prefix)
            ->whereNull('retired_at')
            ->orderBy('code')
            ->limit(max(1, min($limit, 500)))
            ->get(['code', 'kind', 'description', 'retired_at'])
            ->map(fn (stdClass $row): array => self::row($row))
            ->all());
    }

    /**
     * The suggested rate for $code: its own, or else the nearest one above
     * it (subheading, heading, chapter). One query.
     *
     * @return Suggestion|null
     */
    public function suggestion(string $code): ?array
    {
        $code = HsnImport::normaliseCode($code);

        if ($code === null) {
            return null;
        }

        $prefixes = array_values(array_unique(array_filter([
            $code,
            strlen($code) >= 6 ? substr($code, 0, 6) : null,
            strlen($code) >= 4 ? substr($code, 0, 4) : null,
            substr($code, 0, 2),
        ])));

        $row = $this->table()
            ->whereIn('code', $prefixes)
            ->whereNull('retired_at')
            ->whereNotNull('suggested_rate')
            ->orderByRaw('length(code) DESC')
            ->first(['code', 'suggested_rate', 'rate_source', 'rate_effective_from']);

        return $row === null ? null : [
            'code' => (string) $row->code,
            'rate' => Decimal::trim((string) $row->suggested_rate),
            'source' => (string) $row->rate_source,
            'effective_from' => substr((string) $row->rate_effective_from, 0, 10),
        ];
    }

    /**
     * Many codes at once, retired or not, by code as normalised: for a file
     * of items (ADR 0033). One query.
     *
     * @param  list<string>  $codes
     * @return array<string, HsnRow>
     */
    public function findMany(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map(HsnImport::normaliseCode(...), $codes), fn (?string $code): bool => $code !== null)));

        if ($codes === []) {
            return [];
        }

        $found = [];

        foreach ($this->table()->whereIn('code', $codes)->get(['code', 'kind', 'description', 'retired_at']) as $row) {
            $found[(string) $row->code] = self::row($row);
        }

        return $found;
    }

    /**
     * Which of $codes have been retired since they were set: an item keeps
     * its code and is flagged (ADR 0028 §4). One query.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public function retiredAmong(array $codes): array
    {
        $codes = array_values(array_unique($codes));

        if ($codes === []) {
            return [];
        }

        return array_values(array_map(strval(...), $this->table()->whereIn('code', $codes)->whereNotNull('retired_at')->pluck('code')->all()));
    }

    /**
     * Whether hsn:import has loaded the library yet. Until it has, an item
     * can't take a code, and the form says why (runbook hsn-import.md).
     */
    public function isLoaded(): bool
    {
        return $this->table()->exists();
    }

    private function table(): Builder
    {
        return $this->db->connection($this->connection)->table('hsn_codes');
    }

    /**
     * @return HsnRow
     */
    private static function row(stdClass $row): array
    {
        return [
            'code' => (string) $row->code,
            'kind' => (string) $row->kind,
            'description' => (string) $row->description,
            'retired' => $row->retired_at !== null,
        ];
    }
}
