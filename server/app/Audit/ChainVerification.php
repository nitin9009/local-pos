<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * The result of checking one audit chain.
 */
final readonly class ChainVerification
{
    private function __construct(
        public bool $intact,
        public int $entries,
        public ?string $lastHash,
        public ?int $brokenAtSeq,
        public ?string $problem,
    ) {}

    public static function intact(int $entries, ?string $lastHash): self
    {
        return new self(true, $entries, $lastHash, null, null);
    }

    public static function broken(int $entriesBefore, ?string $lastGoodHash, int $atSeq, string $problem): self
    {
        return new self(false, $entriesBefore, $lastGoodHash, $atSeq, $problem);
    }
}
