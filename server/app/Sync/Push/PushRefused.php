<?php

declare(strict_types=1);

namespace App\Sync\Push;

use RuntimeException;

/**
 * A pushed batch refused as a whole (ADR 0039), after the device proved
 * its key: malformed (422), or reusing sequence numbers with other
 * content (409). Nothing in it was stored.
 */
final class PushRefused extends RuntimeException
{
    public const MALFORMED = 'malformed';

    public const SEQUENCE_CONFLICT = 'sequence_conflict';

    private function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $httpStatus,
        public readonly ?int $seq = null,
        public readonly ?int $acceptedThrough = null,
    ) {
        parent::__construct($message);
    }

    /**
     * The same refusal, saying where the device's entries are complete
     * (ADR 0039 §11): every answer to a proven device carries it.
     */
    public function withAcceptedThrough(int $acceptedThrough): self
    {
        return new self($this->reason, $this->getMessage(), $this->httpStatus, $this->seq, $acceptedThrough);
    }

    public static function malformed(string $message): self
    {
        return new self(self::MALFORMED, $message, 422);
    }

    public static function conflict(int $seq): self
    {
        return new self(self::SEQUENCE_CONFLICT, (string) __('Entry :seq was already received with other content. This device needs attention: an Admin must revoke it and record its last numbers.', ['seq' => $seq]), 409, $seq);
    }
}
