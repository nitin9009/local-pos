<?php

declare(strict_types=1);

namespace App\Sync\Push;

use App\Models\DeviceBillHold;
use RuntimeException;

/**
 * Why DeviceBillPoster can't post a counter's bill (ADR 0044): the hold's
 * reason, one of DeviceBillHold::REASONS, and a translated detail. Never
 * leaves the poster when it posts; when an Admin accepts a held bill, it
 * is the refusal they see.
 */
final class DeviceBillHeld extends RuntimeException
{
    public function __construct(public readonly string $reason, string $detail)
    {
        if (! in_array($reason, DeviceBillHold::REASONS, true)) {
            throw new \LogicException("Unknown hold reason {$reason}.");
        }

        parent::__construct($detail);
    }
}
