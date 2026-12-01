<?php

declare(strict_types=1);

namespace App\Invitations;

use DomainException;

/**
 * The invitation can't be accepted: wrong token, used, revoked, expired,
 * or for another email address (ADR 0020). The message is already
 * translated and safe to show.
 */
final class InvalidInvitation extends DomainException {}
