<?php

declare(strict_types=1);

namespace App\Sync\Push;

use InvalidArgumentException;

/**
 * A bill sent before the bill format was fixed (S7a, ADR 0044): its number
 * and date, but no lines to post. Held as old_format.
 */
final class OldBillFormat extends InvalidArgumentException {}
