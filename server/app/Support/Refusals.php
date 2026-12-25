<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use InvalidArgumentException;

/**
 * Collects a form's refusals field by field, then throws them together as
 * FieldErrors. The first reason for a field wins: later checks of the same
 * field usually depend on the earlier one passing.
 */
final class Refusals
{
    /** @var array<string, string> */
    private array $errors = [];

    public function add(string $field, string $reason): void
    {
        $this->errors[$field] ??= $reason;
    }

    /**
     * Runs a check that throws, and files its reason under $field. A
     * FieldErrors from the check keeps its own fields.
     *
     * @template T
     *
     * @param  Closure(): T  $check
     * @return T|null null when the check refused
     */
    public function check(string $field, Closure $check): mixed
    {
        try {
            return $check();
        } catch (FieldErrors $e) {
            foreach ($e->errors as $key => $reason) {
                $this->add($key, $reason);
            }
        } catch (InvalidArgumentException $e) {
            $this->add($field, $e->getMessage());
        }

        return null;
    }

    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    /** Whether anything has been refused yet. */
    public function any(): bool
    {
        return $this->errors !== [];
    }

    /**
     * @throws FieldErrors
     */
    public function throwIfAny(): void
    {
        if ($this->errors !== []) {
            throw new FieldErrors($this->errors);
        }
    }
}
