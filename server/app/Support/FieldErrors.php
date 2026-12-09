<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * A service's refusal of one or more fields, each with its translated
 * reason, so a form can show every problem next to its field at once.
 *
 * It is an InvalidArgumentException whose message is the first reason, so
 * callers that only show one message keep working.
 */
final class FieldErrors extends InvalidArgumentException
{
    /**
     * @param  non-empty-array<string, string>  $errors  field => reason
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct((string) reset($errors));
    }

    public static function of(string $field, string $reason): self
    {
        return new self([$field => $reason]);
    }
}
