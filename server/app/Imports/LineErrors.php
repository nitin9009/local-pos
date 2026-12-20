<?php

declare(strict_types=1);

namespace App\Imports;

/**
 * What is wrong with a file, line by line and column by column (ADR 0033).
 * Each reason is translated and never includes a party's details. Only
 * the first KEPT are kept; all are counted.
 */
final class LineErrors
{
    public const KEPT = 500;

    /** @var list<array{line: int|null, column: string|null, message: string, help?: string}> */
    private array $errors = [];

    private int $count = 0;

    /** @var array<int, true> */
    private array $lines = [];

    /** A problem with a line's column, or with the whole file when $line is null. */
    /**
     * @param  'financial_years'|null  $help  a page that puts it right, linked for those who may use it
     */
    public function add(?int $line, ?string $column, string $message, ?string $help = null): void
    {
        $this->count++;

        if ($line !== null) {
            $this->lines[$line] = true;
        }

        if (count($this->errors) < self::KEPT) {
            $this->errors[] = ['line' => $line, 'column' => $column, 'message' => $message, ...($help === null ? [] : ['help' => $help])];
        }
    }

    public function onLine(int $line): bool
    {
        return isset($this->lines[$line]);
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @return list<array{line: int|null, column: string|null, message: string, help?: string}> in file order */
    public function all(): array
    {
        $errors = $this->errors;
        usort($errors, fn (array $a, array $b): int => ($a['line'] ?? 0) <=> ($b['line'] ?? 0));

        return $errors;
    }
}
