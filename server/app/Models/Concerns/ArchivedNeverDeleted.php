<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use LogicException;

/**
 * Archived, never deleted (ADR 0028): the table's guard_delete trigger
 * refuses a DELETE anyway; this stops one being attempted.
 */
trait ArchivedNeverDeleted
{
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    protected function performDeleteOnModel(): never
    {
        throw new LogicException(static::class.' rows are archived, never deleted.');
    }
}
