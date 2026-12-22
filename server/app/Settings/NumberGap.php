<?php

declare(strict_types=1);

namespace App\Settings;

/**
 * A run of missing numbers in a counter's device series (ADR 0037).
 */
final readonly class NumberGap
{
    /**
     * @param  string|null  $reason  'lost_with_device' when an Admin's handover gave it; null while unexplained
     * @param  string|null  $device  the device the numbers were lost with
     */
    public function __construct(
        public string $counterId,
        public string $counter,
        public string $docType,
        public string $from,
        public string $to,
        public int $count,
        public ?string $reason,
        public ?string $device,
    ) {}
}
