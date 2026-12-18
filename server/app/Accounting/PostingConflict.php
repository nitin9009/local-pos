<?php

declare(strict_types=1);

namespace App\Accounting;

use App\Models\Voucher;
use InvalidArgumentException;

/**
 * The same document was sent to be posted again, with different content
 * (ADR 0031 §5). The first posting stands; this one is refused, logged and
 * audited as voucher.repost_refused.
 */
final class PostingConflict extends InvalidArgumentException
{
    public function __construct(public readonly Voucher $existing)
    {
        parent::__construct((string) __('This entry was posted already, as :number, with different lines. Nothing more was posted. Start a new entry to post it again.', [
            'number' => $existing->number,
        ]));
    }
}
