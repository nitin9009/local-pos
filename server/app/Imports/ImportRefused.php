<?php

declare(strict_types=1);

namespace App\Imports;

use InvalidArgumentException;

/**
 * A file that can't be read as an import at all (ADR 0033): not UTF-8, a
 * workbook, semicolons, unknown columns. Each reason is translated, and
 * shown under the file field.
 */
final class ImportRefused extends InvalidArgumentException
{
    /**
     * @param  list<string>  $reasons
     */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(implode(' ', $reasons));
    }

    public static function because(string $reason): self
    {
        return new self([$reason]);
    }
}
