<?php

declare(strict_types=1);

namespace App\Sync\Push;

/**
 * What became of a received bill (ADR 0039).
 */
final readonly class BillPosting
{
    /** Stored and numbered; nothing posts it yet (S7a), or it waits for S3. */
    public const WAITING = 'waiting';

    /** Posted, with its voucher (S3). */
    public const POSTED = 'posted';

    /** Held for review: the posting couldn't be made (S3). */
    public const HELD = 'held';

    public function __construct(
        public string $status,
        public ?string $voucherId = null,
        public ?string $reason = null,
    ) {}
}
