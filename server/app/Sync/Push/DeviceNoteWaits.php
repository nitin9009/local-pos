<?php

declare(strict_types=1);

namespace App\Sync\Push;

use RuntimeException;

/**
 * A counter's credit note whose bill isn't in the books yet, nor held or
 * rejected (ADR 0044 amendment): it waits, and posts when its bill does.
 */
final class DeviceNoteWaits extends RuntimeException {}
