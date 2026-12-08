<?php

declare(strict_types=1);

namespace App\EInvoicing;

use InvalidArgumentException;

/**
 * A turnover declaration refused for a reason the user can fix, with the
 * form field it belongs to. The message is already translated.
 */
final class DeclarationRefused extends InvalidArgumentException
{
    public function __construct(string $message, public readonly string $field = 'turnover')
    {
        parent::__construct($message);
    }
}
