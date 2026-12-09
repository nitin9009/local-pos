<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Logger as Monolog;

/**
 * A `tap` on every log channel (config/logging.php): adds the
 * PersonalDataProcessor, so nothing logged or reported carries a phone
 * number, email address or postal address (ADR 0029 §5). A stack takes
 * its channels' processors with it.
 */
final class RedactPersonalData
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor(new PersonalDataProcessor);
        }
    }
}
