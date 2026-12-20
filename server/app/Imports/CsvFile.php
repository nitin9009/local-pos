<?php

declare(strict_types=1);

namespace App\Imports;

/**
 * A CSV file to import (ADR 0033): UTF-8, comma-separated, with a header
 * row, as Excel's "CSV UTF-8 (Comma delimited)" saves it. A byte-order
 * mark, Windows line endings and quoted commas or line breaks are fine.
 *
 * Refused with guidance, rather than read wrongly: a workbook, a file in
 * another encoding (Excel's ordinary "CSV (Comma delimited)" save, or
 * Unicode text), semicolons or tabs between columns, a column this import
 * doesn't know, a column twice, or a required column missing.
 *
 * Lines are numbered as a spreadsheet numbers its rows: the header is 1.
 * Blank lines are left out.
 *
 * @phpstan-type Row array{line: int, cells: array<string, string>, extra: bool}
 */
final readonly class CsvFile
{
    public const MAX_BYTES = 1_048_576;

    public const MAX_LINES = 2000;

    /**
     * @param  list<string>  $headers  as known columns, in the file's order
     * @param  list<Row>  $rows
     * @param  string  $name  the file's name as uploaded, without its folder
     */
    private function __construct(
        public array $headers,
        public array $rows,
        public string $name = '',
    ) {}

    /** The same file, with the name it was uploaded as. */
    public function named(string $name): self
    {
        return new self($this->headers, $this->rows, $name);
    }

    /**
     * @param  list<string>  $known  the columns this import reads
     * @param  list<string>  $required
     *
     * @throws ImportRefused with translated reasons
     */
    public static function read(string $bytes, array $known, array $required): self
    {
        $bytes = self::checkEncoding($bytes);
        $firstLine = strtok($bytes, "\r\n");
        $firstLine = $firstLine === false ? '' : $firstLine;

        if (! str_contains($firstLine, ',')) {
            if (str_contains($firstLine, ';')) {
                throw ImportRefused::because((string) __('The columns in this file are separated by semicolons, not commas. Excel does this when Windows’ list separator is a semicolon: change it to a comma (Settings → Time & language → Region → Additional settings), then save the file again as “CSV UTF-8 (Comma delimited)”.'));
            }

            if (str_contains($firstLine, "\t")) {
                throw ImportRefused::because((string) __('The columns in this file are separated by tabs, not commas. In Excel, save it as “CSV UTF-8 (Comma delimited)”.'));
            }
        }

        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw ImportRefused::because((string) __('The file couldn’t be read. Try uploading it again.'));
        }

        try {
            fwrite($stream, $bytes);
            rewind($stream);

            $header = fgetcsv($stream, escape: '');
            $headers = self::headers($header === false ? [] : $header, $known, $required);
            $rows = [];
            $line = 1;

            while (($fields = fgetcsv($stream, escape: '')) !== false) {
                $line++;
                $cells = [];
                $extra = false;

                foreach ($fields as $i => $value) {
                    $value = trim((string) $value);
                    $name = $headers[$i] ?? null;

                    if ($name === null || $name === '') {
                        $extra = $extra || $value !== '';

                        continue;
                    }

                    $cells[$name] = $value;
                }

                if (! $extra && implode('', $cells) === '') {
                    continue;
                }

                if (count($rows) === self::MAX_LINES) {
                    throw ImportRefused::because((string) __('A file can have up to :max lines of data. Split it into smaller files.', ['max' => number_format(self::MAX_LINES)]));
                }

                foreach ($headers as $name) {
                    if ($name !== '') {
                        $cells[$name] ??= '';
                    }
                }

                $rows[] = ['line' => $line, 'cells' => $cells, 'extra' => $extra];
            }
        } finally {
            fclose($stream);
        }

        if ($rows === []) {
            throw ImportRefused::because((string) __('The file has a header row but no lines of data.'));
        }

        return new self(array_values(array_filter($headers, fn (string $name): bool => $name !== '')), $rows);
    }

    /** Whether the file has this column. */
    public function has(string $column): bool
    {
        return in_array($column, $this->headers, true);
    }

    /**
     * Whether a value is a number Excel turned into scientific notation
     * ("8.90123E+12"): its digits are lost, so it can't be read back.
     */
    public static function isScientific(string $value): bool
    {
        return preg_match('/^[0-9]+(\.[0-9]+)?[eE]\+?[0-9]+$/', trim($value)) === 1;
    }

    /**
     * Only the shape Excel writes ("8.90123E+12", "8E+12"), for a column
     * whose values may have letters: a SKU such as "12E3" is not caught.
     */
    public static function isExcelScientific(string $value): bool
    {
        return preg_match('/^[0-9]+(\.[0-9]+)?E\+[0-9]+$/', trim($value)) === 1;
    }

    /**
     * A file without a byte-order mark, as valid UTF-8.
     *
     * @throws ImportRefused
     */
    private static function checkEncoding(string $bytes): string
    {
        if (str_starts_with($bytes, "PK\x03\x04")) {
            throw ImportRefused::because((string) __('This is an Excel workbook, not a CSV file. In Excel, choose File → Save As and pick “CSV UTF-8 (Comma delimited) (*.csv)”, then upload that file.'));
        }

        $utf8 = (string) __('This file isn’t saved as UTF-8, so letters such as ₹ or Hindi would come out wrong. In Excel, choose File → Save As and pick “CSV UTF-8 (Comma delimited) (*.csv)”, then upload that file.');

        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            throw ImportRefused::because($utf8);
        }

        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }

        if (! mb_check_encoding($bytes, 'UTF-8')) {
            throw ImportRefused::because($utf8);
        }

        if (trim($bytes) === '') {
            throw ImportRefused::because((string) __('The file is empty.'));
        }

        return $bytes;
    }

    /**
     * The header row as known column names, '' for a blank heading. Names
     * match whatever their case and spacing: "Sale price" is sale_price.
     *
     * @param  array<int, string|null>  $header
     * @param  list<string>  $known
     * @param  list<string>  $required
     * @return list<string>
     *
     * @throws ImportRefused
     */
    private static function headers(array $header, array $known, array $required): array
    {
        $names = [];
        $reasons = [];

        foreach ($header as $heading) {
            $name = trim((string) preg_replace('/[\s\-]+/u', '_', mb_strtolower(trim((string) $heading))), '_');

            if ($name !== '' && ! in_array($name, $known, true)) {
                $reasons[] = (string) __('The column “:column” isn’t one this import knows. Check its heading against the column guide.', ['column' => trim((string) $heading)]);
            } elseif ($name !== '' && in_array($name, $names, true)) {
                $reasons[] = (string) __('The column “:column” is in the file twice.', ['column' => $name]);
            }

            $names[] = $name;
        }

        foreach ($required as $name) {
            if (! in_array($name, $names, true)) {
                $reasons[] = (string) __('The file needs a “:column” column.', ['column' => $name]);
            }
        }

        if ($reasons !== []) {
            throw new ImportRefused($reasons);
        }

        return $names;
    }
}
