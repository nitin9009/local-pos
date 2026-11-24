<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * An audit entry that has just been appended.
 */
final readonly class AuditRecord
{
    public function __construct(
        public string $id,
        public int $seq,
        public string $hash,
    ) {}
}
