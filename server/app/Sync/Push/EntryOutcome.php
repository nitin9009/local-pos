<?php

declare(strict_types=1);

namespace App\Sync\Push;

/**
 * What became of one pushed entry (ADR 0039): stored (and, for a bill,
 * numbered and posted or waiting), or held in the quarantine with a
 * reason. Never refused: either way the counter may drop it.
 */
final readonly class EntryOutcome
{
    public const STORED = 'stored';

    public const HELD = 'held';

    private function __construct(
        public string $result,
        public ?string $reason = null,
        public ?string $detail = null,
        public ?string $conflictId = null,
    ) {}

    public static function stored(): self
    {
        return new self(self::STORED);
    }

    public static function held(string $reason, ?string $detail = null, ?string $conflictId = null): self
    {
        return new self(self::HELD, $reason, $detail === null ? null : mb_substr($detail, 0, 500), $conflictId);
    }
}
