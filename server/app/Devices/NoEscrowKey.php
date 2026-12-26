<?php

declare(strict_types=1);

namespace App\Devices;

use RuntimeException;

/**
 * No escrow key is in place yet (config/escrow.php names none), so the
 * server takes no blob. The counter keeps its blob and sends it once a pull
 * names a key (ADR 0047 §7).
 */
final class NoEscrowKey extends RuntimeException
{
    public function __construct()
    {
        parent::__construct((string) __('The server has no key escrow key yet. Keep the blob and send it when a pull names a key.'));
    }
}
