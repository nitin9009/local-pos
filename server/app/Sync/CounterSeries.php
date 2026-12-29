<?php

declare(strict_types=1);

namespace App\Sync;

use App\EInvoicing\EInvoicing;
use App\Models\Counter;
use App\Settings\DocumentNumbering;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Where a counter's own numbering stands, sent in full on every pull's
 * first page (ADR 0038 amendment of 28 Dec 2026, A5-0): for each document
 * type the device numbers (DocumentNumbering::TYPES), in this financial
 * year and the next, the prefix and running-number width the counter's
 * format gives now, and the last number the server has in that series.
 *
 * The last number includes a handover's cutoff (ADR 0037 §5), so a
 * replacement PC carries on after it. The counter numbers from the higher
 * of this and its own last number, never lower. Next year's entry lets a
 * counter offline over 31 March start the new year's series at 1.
 *
 * A type and year whose series the device can't number (a format that
 * doesn't expand, or a series of that prefix owned by the server or by
 * another counter) is left out: the counter doesn't bill that document
 * until a pull brings it. One query.
 */
final readonly class CounterSeries
{
    /** Financial years sent, from this one. */
    public const YEARS = 2;

    public function __construct(
        private DocumentNumbering $numbering,
        private DatabaseManager $db,
    ) {}

    /**
     * @return list<array{doc_type: string, financial_year: int, prefix: string, width: int, last_number: int}>
     */
    public function of(Counter $counter): array
    {
        $counter->loadMissing('branch');
        $first = EInvoicing::currentFinancialYear();
        $years = range($first, $first + self::YEARS - 1);
        $wanted = [];

        foreach (DocumentNumbering::TYPES as $docType) {
            foreach ($years as $year) {
                try {
                    [$prefix, $width] = $this->numbering->prefixFor($counter, $docType, $year);
                } catch (InvalidArgumentException) {
                    continue;
                }

                if ($prefix !== '' && $width > 0) {
                    $wanted[] = ['doc_type' => $docType, 'financial_year' => $year, 'prefix' => $prefix, 'width' => $width];
                }
            }
        }

        if ($wanted === []) {
            return [];
        }

        $rows = $this->db->connection()->select(
            'SELECT doc_type, financial_year, prefix, last_number, mode, counter_id, width FROM public.document_series
             WHERE company_id = ? AND financial_year IN ('.implode(', ', array_fill(0, count($years), '?')).')',
            [$counter->branch->company_id, ...$years],
        );
        $existing = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $existing[$row['doc_type'].' '.$row['financial_year'].' '.$row['prefix']] = $row;
        }

        $series = [];

        foreach ($wanted as $entry) {
            $row = $existing[$entry['doc_type'].' '.$entry['financial_year'].' '.$entry['prefix']] ?? null;

            if ($row !== null && ($row['mode'] !== 'device' || $row['counter_id'] !== $counter->id || (int) $row['width'] !== $entry['width'])) {
                continue;
            }

            $series[] = [...$entry, 'last_number' => $row === null ? 0 : (int) $row['last_number']];
        }

        return $series;
    }
}
