<?php

declare(strict_types=1);

namespace App\Settings;

use App\Models\Company;
use App\Models\DocumentNumberConflict;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;

/**
 * The missing numbers of a company's device series in a financial year,
 * with their counter, and the quarantine (ADR 0037; CGST Rule 46, GSTR-1
 * Table 13).
 *
 * A gap is a run of running numbers from 1 to the series' last that no
 * bill has recorded: bills not yet synced, or lost. Where an Admin's
 * handover gave the reason ("lost with device X"), the run carries it;
 * numbers that arrive later still fill it. A fixed number of queries.
 */
final readonly class NumberGaps
{
    public function __construct(private DatabaseManager $db) {}

    /**
     * @return list<NumberGap> by counter's series, in running-number order
     */
    public function forCompany(Company $company, int $financialYear): array
    {
        $connection = $this->db->connection();

        $runs = $connection->select(<<<'SQL'
            SELECT m.series_id, s.doc_type, s.prefix, s.width, s.counter_id, c.name AS counter_name,
                   min(m.seq) AS first_seq, max(m.seq) AS last_seq
            FROM (
                SELECT s.id AS series_id, g.seq,
                       g.seq - row_number() OVER (PARTITION BY s.id ORDER BY g.seq) AS run
                FROM public.document_series s
                CROSS JOIN LATERAL pg_catalog.generate_series(1::bigint, s.last_number) AS g(seq)
                WHERE s.company_id = ? AND s.financial_year = ? AND s.mode = 'device'
                  AND NOT EXISTS (
                      SELECT 1 FROM public.document_numbers n
                      WHERE n.series_id = s.id AND n.seq = g.seq
                  )
            ) m
            JOIN public.document_series s ON s.id = m.series_id
            JOIN public.counters c ON c.id = s.counter_id
            GROUP BY m.series_id, m.run, s.doc_type, s.prefix, s.width, s.counter_id, c.name
            ORDER BY c.name, s.doc_type, s.prefix, first_seq
            SQL, [$company->id, $financialYear]);

        if ($runs === []) {
            return [];
        }

        $seriesIds = array_values(array_unique(array_map(fn (object $run): string => (string) ((array) $run)['series_id'], $runs)));
        $reasons = [];

        foreach ($connection->select(
            'SELECT g.series_id, g.from_seq, g.to_seq, g.reason, d.name AS device_name
             FROM public.document_number_gaps g
             LEFT JOIN public.devices d ON d.id = g.device_id
             WHERE g.series_id IN ('.implode(', ', array_fill(0, count($seriesIds), '?')).')
             ORDER BY g.from_seq',
            $seriesIds,
        ) as $row) {
            $found = (array) $row;
            $reasons[(string) $found['series_id']][] = [
                'from' => (int) $found['from_seq'],
                'to' => (int) $found['to_seq'],
                'reason' => (string) $found['reason'],
                'device' => $found['device_name'] === null ? null : (string) $found['device_name'],
            ];
        }

        $gaps = [];

        foreach ($runs as $row) {
            $run = (array) $row;
            $seriesId = (string) $run['series_id'];
            $from = (int) $run['first_seq'];
            $to = (int) $run['last_seq'];

            foreach (self::split($from, $to, $reasons[$seriesId] ?? []) as [$first, $last, $reason]) {
                $gaps[] = new NumberGap(
                    counterId: (string) $run['counter_id'],
                    counter: (string) $run['counter_name'],
                    docType: (string) $run['doc_type'],
                    from: self::number((string) $run['prefix'], (int) $run['width'], $first),
                    to: self::number((string) $run['prefix'], (int) $run['width'], $last),
                    count: $last - $first + 1,
                    reason: $reason['reason'] ?? null,
                    device: $reason['device'] ?? null,
                );
            }
        }

        return $gaps;
    }

    /**
     * The quarantine: printed bills whose numbers couldn't be recorded, the
     * newest first.
     *
     * @return Collection<int, DocumentNumberConflict>
     */
    public function quarantined(Company $company, int $financialYear): Collection
    {
        return DocumentNumberConflict::query()
            ->where('company_id', $company->id)
            ->where('financial_year', $financialYear)
            ->with(['counter:id,name', 'device:id,name'])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * A run of missing numbers, cut where an Admin's reasons start and end.
     *
     * @param  list<array{from: int, to: int, reason: string, device: string|null}>  $reasons  in order, not overlapping
     * @return list<array{0: int, 1: int, 2: array{from: int, to: int, reason: string, device: string|null}|null}>
     */
    private static function split(int $from, int $to, array $reasons): array
    {
        $parts = [];
        $at = $from;

        foreach ($reasons as $reason) {
            if ($reason['to'] < $at || $reason['from'] > $to) {
                continue;
            }

            if ($reason['from'] > $at) {
                $parts[] = [$at, $reason['from'] - 1, null];
            }

            $end = min($reason['to'], $to);
            $parts[] = [max($reason['from'], $at), $end, $reason];
            $at = $end + 1;
        }

        if ($at <= $to) {
            $parts[] = [$at, $to, null];
        }

        return $parts;
    }

    private static function number(string $prefix, int $width, int $seq): string
    {
        return $prefix.str_pad((string) $seq, $width, '0', STR_PAD_LEFT);
    }
}
