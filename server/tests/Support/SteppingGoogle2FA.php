<?php

declare(strict_types=1);

namespace Tests\Support;

use PragmaRX\Google2FA\Google2FA;

/**
 * Google2FA with a clock a test can move on by whole 30-second steps.
 *
 * Fortify refuses an authenticator code from the step it last accepted, or
 * an earlier one (since 1.45; before, only the same code). A test that
 * steps up more than once moves the clock on between step-ups, as a person
 * waits for the next code, instead of waiting 30 seconds or reusing an
 * older code.
 */
final class SteppingGoogle2FA extends Google2FA
{
    private int $steps = 0;

    public function nextStep(): void
    {
        $this->steps++;
    }

    public function getTimestamp()
    {
        return parent::getTimestamp() + $this->steps;
    }
}
