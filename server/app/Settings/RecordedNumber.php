<?php

declare(strict_types=1);

namespace App\Settings;

/**
 * What became of a number a counter's device issued (ADR 0037).
 */
final readonly class RecordedNumber
{
    /** Recorded now: the next number, a later one (leaving a gap) or an earlier missing one. */
    public const RECORDED = 'recorded';

    /** The same bill sent again: the first record stands. */
    public const ALREADY_RECORDED = 'already_recorded';

    /** Kept in the quarantine for an Admin (DocumentNumberConflict). */
    public const QUARANTINED = 'quarantined';

    /**
     * @param  string  $id  the document_numbers row, or the quarantine row when quarantined
     * @param  string|null  $reason  why it was quarantined
     * @param  bool  $fillsGap  an earlier missing number, arriving late
     * @param  int|null  $jumpedFrom  the series' last number before a jump of more than 1,000
     */
    public function __construct(
        public string $status,
        public string $id,
        public string $number,
        public ?string $reason = null,
        public bool $fillsGap = false,
        public ?int $jumpedFrom = null,
    ) {}
}
