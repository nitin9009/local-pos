<?php

declare(strict_types=1);

namespace App\Audit;

use Closure;

/**
 * Where the changes being made come from, added to the context of every
 * audit entry written meanwhile: the import that created a record, so its
 * item.created or party.created entry names it (ADR 0033).
 *
 * Scoped: reset for every request and job.
 */
final class AuditSource
{
    /** @var array<string, string> */
    private array $context = [];

    /**
     * Runs $work with $context added to its audit entries, then takes it
     * away again, whatever happens.
     *
     * @template T
     *
     * @param  array<string, string>  $context
     * @param  Closure(): T  $work
     * @return T
     */
    public function during(array $context, Closure $work): mixed
    {
        $before = $this->context;
        $this->context = [...$before, ...$context];

        try {
            return $work();
        } finally {
            $this->context = $before;
        }
    }

    /** @return array<string, string> */
    public function context(): array
    {
        return $this->context;
    }
}
