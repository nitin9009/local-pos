<?php

declare(strict_types=1);

namespace App\Settings;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Invoice number formats (ADR 0025 §5, CGST Rule 46 (1)(b)): at most 16
 * characters, only letters, digits, "-" and "/", unique within a financial
 * year.
 *
 * A format is literal text and tokens:
 *  - {FY}     the financial year, 2627 for 2026-27;
 *  - {FY:-}   the financial year as 26-27;
 *  - {BR}     the branch code;
 *  - {CTR}    the counter code;
 *  - {SEQ:n}  the running number, exactly n digits (1–10), always last.
 * Each must appear at most once; {FY} (in one form) and {SEQ:n} are required.
 */
final class SeriesFormat
{
    public const MAX_LENGTH = 16;

    /** A counter code's longest length (ADR 0037): "GWL01/R2627/0001" is 16. */
    public const MAX_COUNTER_CODE = 5;

    private const TOKEN = '/\{(FY|FY:-|BR|CTR|SEQ:(\d{1,2}))\}/';

    /**
     * The parts of a format, in order.
     *
     * @return list<array{0: string, 1: string|int}> [kind, literal text or SEQ width]
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function parse(string $format): array
    {
        $parts = [];
        $offset = 0;
        preg_match_all(self::TOKEN, $format, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($matches as $match) {
            [$token, $at] = $match[0];
            if ($at > $offset) {
                $parts[] = ['literal', substr($format, $offset, $at - $offset)];
            }

            $parts[] = match (true) {
                $token === '{FY}' => ['fy', ''],
                $token === '{FY:-}' => ['fy_dash', ''],
                $token === '{BR}' => ['br', ''],
                $token === '{CTR}' => ['ctr', ''],
                default => ['seq', isset($match[2]) ? (int) $match[2][0] : 0],
            };
            $offset = $at + strlen($token);
        }

        if ($offset < strlen($format)) {
            $parts[] = ['literal', substr($format, $offset)];
        }

        foreach ($parts as [$kind, $text]) {
            if ($kind === 'literal' && preg_match('/^[A-Za-z0-9\/-]+$/', (string) $text) !== 1) {
                throw new InvalidArgumentException(str_contains((string) $text, '{')
                    ? (string) __('Use only {FY}, {FY:-}, {BR}, {CTR} and {SEQ:n} in an invoice number format.')
                    : (string) __('An invoice number may contain only letters, digits, "-" and "/".'));
            }
        }

        $kinds = array_column($parts, 0);
        $counts = array_count_values($kinds);
        $years = ($counts['fy'] ?? 0) + ($counts['fy_dash'] ?? 0);

        if (($counts['seq'] ?? 0) !== 1 || end($kinds) !== 'seq') {
            throw new InvalidArgumentException((string) __('An invoice number format needs one running number, {SEQ:n}, at the end.'));
        }

        $last = end($parts);
        $width = $last === false ? 0 : (int) $last[1];
        if ($width < 1 || $width > 10) {
            throw new InvalidArgumentException((string) __('The running number has 1 to 10 digits.'));
        }

        if ($years !== 1) {
            throw new InvalidArgumentException((string) __('An invoice number format needs the financial year, {FY} or {FY:-}, once: numbers start again each year.'));
        }

        if (($counts['br'] ?? 0) > 1 || ($counts['ctr'] ?? 0) > 1) {
            throw new InvalidArgumentException((string) __('Use {BR} and {CTR} at most once each.'));
        }

        return $parts;
    }

    /**
     * The longest number the format can make, given the longest branch and
     * counter codes it will use: at most 16 characters.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function assertFits(string $format, int $longestBranchCode, int $longestCounterCode): void
    {
        $length = self::longest($format, $longestBranchCode, $longestCounterCode);

        if ($length > self::MAX_LENGTH) {
            throw new InvalidArgumentException((string) __('Invoice numbers in this format can reach :length characters; the GST limit is 16. Shorten the format or the codes it uses.', ['length' => $length]));
        }
    }

    /**
     * The length of the longest number the format can make: the highest
     * running number, with the longest branch and counter codes.
     *
     * @throws InvalidArgumentException with a translated reason
     */
    public static function longest(string $format, int $longestBranchCode, int $longestCounterCode): int
    {
        $length = 0;
        foreach (self::parse($format) as [$kind, $text]) {
            $length += match ($kind) {
                'literal' => strlen((string) $text),
                'fy' => 4,
                'fy_dash' => 5,
                'br' => $longestBranchCode,
                'ctr' => $longestCounterCode,
                default => (int) $text,
            };
        }

        return $length;
    }

    /**
     * Whether a branch or counter code may appear in an invoice number.
     */
    public static function codeFits(string $code): bool
    {
        return preg_match('/^[A-Za-z0-9\/-]+$/', $code) === 1;
    }

    /**
     * Everything before the running number, for a given year and codes.
     *
     * @return array{0: string, 1: int} [prefix, running-number width]
     */
    public static function prefix(string $format, int $yearStart, string $branchCode, string $counterCode): array
    {
        $prefix = '';
        $width = 0;
        $short = sprintf('%02d', $yearStart % 100);
        $next = sprintf('%02d', ($yearStart + 1) % 100);

        foreach (self::parse($format) as [$kind, $text]) {
            match ($kind) {
                'literal' => $prefix .= (string) $text,
                'fy' => $prefix .= $short.$next,
                'fy_dash' => $prefix .= $short.'-'.$next,
                'br' => $prefix .= $branchCode,
                'ctr' => $prefix .= $counterCode,
                default => $width = (int) $text,
            };
        }

        return [$prefix, $width];
    }

    /** The first number of the year, as a preview. */
    public static function example(string $format, int $yearStart, string $branchCode, string $counterCode): string
    {
        [$prefix, $width] = self::prefix($format, $yearStart, $branchCode, $counterCode);

        return $prefix.str_pad('1', $width, '0', STR_PAD_LEFT);
    }

    /** The Indian financial year (April to March) that $date falls in, by its starting year. */
    public static function yearOf(CarbonImmutable $date): int
    {
        return $date->month >= 4 ? $date->year : $date->year - 1;
    }

    /**
     * Whether two counters could issue the same number in a year: equal
     * prefixes, or one prefix that begins the other.
     *
     * @param  array{0: string, 1: int}  $a
     * @param  array{0: string, 1: int}  $b
     */
    public static function overlap(array $a, array $b): bool
    {
        return str_starts_with($a[0], $b[0]) || str_starts_with($b[0], $a[0]);
    }
}
