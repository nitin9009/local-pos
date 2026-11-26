<?php

declare(strict_types=1);

namespace App\Platform\Users;

use DomainException;

/**
 * Refuses to leave the platform with no active Super Admin (ADR 0018).
 */
final class LastActiveSuperAdmin extends DomainException {}
