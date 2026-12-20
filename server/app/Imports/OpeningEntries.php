<?php

declare(strict_types=1);

namespace App\Imports;

use App\Accounting\FinancialYears;
use App\Accounting\PostingService;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Support\FieldErrors;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * What the opening stock and opening balance imports share (ADR 0033,
 * amendment of 20 Dec 2026):
 *
 *  - each company's books: the day they begin, and whether it is locked
 *    (opening entries are dated that day, and never posted late);
 *  - one voucher per branch or company, in parts of up to 500 lines, each
 *    with its entry ID fixed at the check and a narration naming the file;
 *  - a refusal of a part, by the file's lines.
 */
final readonly class OpeningEntries
{
    public function __construct(
        private FinancialYears $years,
    ) {}

    /**
     * Each company's books: the day they begin (null before a year is open)
     * and whether that day is locked. One query.
     *
     * @param  list<Company>  $companies
     * @return array<string, array{begin: string|null, locked: bool}>
     */
    public function books(array $companies): array
    {
        if ($companies === []) {
            return [];
        }

        $years = FinancialYear::query()
            ->whereIn('company_id', array_map(fn (Company $company): string => $company->id, $companies))
            ->orderBy('starts_on')
            ->get()
            ->groupBy('company_id');
        $books = [];

        foreach ($companies as $company) {
            $begin = $this->years->beginOf($years->get($company->id) ?? new Collection);
            $locked = $company->books_locked_through?->toDateString();
            $books[$company->id] = ['begin' => $begin, 'locked' => $begin !== null && $locked !== null && $begin <= $locked];
        }

        return $books;
    }

    /**
     * Why a company's books can't take opening entries now, or null.
     *
     * @param  array{begin: string|null, locked: bool}  $book
     */
    public static function bookRefusal(array $book, string $company): ?string
    {
        if ($book['begin'] === null) {
            return (string) __('The books of :company aren’t open yet. Open a financial year first.', ['company' => $company]);
        }

        return $book['locked']
            ? (string) __('The books of :company are locked on the day they begin, so opening entries can’t be added. Unlock them in Financial years, then check the file again.', ['company' => $company])
            : null;
    }

    /**
     * The lines of one branch or company as vouchers: up to 500 lines each,
     * in file order, each with its own entry ID and narration.
     *
     * @template TLine of array{line: int}
     *
     * @param  list<TLine>  $lines
     * @return list<array{first_line: int, last_line: int, entry_id: string, narration: string, part: int, parts: int, lines: list<TLine>}>
     */
    public static function parts(array $lines, string $fileName): array
    {
        $chunks = array_chunk($lines, PostingService::MAX_LINES);
        $parts = [];

        foreach ($chunks as $i => $chunk) {
            $numbers = array_map(fn (array $line): int => $line['line'], $chunk);
            $parts[] = [
                'first_line' => min($numbers),
                'last_line' => max($numbers),
                'entry_id' => (string) Str::uuid7(),
                'narration' => self::narration($fileName, $i + 1, count($chunks)),
                'part' => $i + 1,
                'parts' => count($chunks),
                'lines' => $chunk,
            ];
        }

        return $parts;
    }

    public static function narration(string $fileName, int $part, int $parts): string
    {
        $text = $parts === 1
            ? (string) __('Imported from :file', ['file' => $fileName])
            : (string) __('Imported from :file, part :part of :parts', ['file' => $fileName, 'part' => $part, 'parts' => $parts]);

        return mb_substr($text, 0, PostingService::NARRATION_MAX);
    }

    /**
     * A service's refusal of a part, by the file's lines: "Line 12: …".
     *
     * @param  list<mixed>  $lines  the part's lines, each with its line in the file
     */
    public static function onLines(FieldErrors $refusal, array $lines): string
    {
        $reasons = [];

        foreach ($refusal->errors as $field => $reason) {
            $index = preg_match('/^lines\.(\d+)\./', $field, $match) === 1 ? (int) $match[1] : null;
            $line = $index === null ? null : $lines[$index] ?? null;
            $number = is_array($line) && is_int($line['line'] ?? null) ? $line['line'] : null;
            $reasons[] = $number === null ? $reason : (string) __('Line :line: :reason', ['line' => $number, 'reason' => $reason]);
        }

        return implode(' ', array_values(array_unique($reasons)));
    }
}
