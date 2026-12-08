<?php

declare(strict_types=1);

/*
 * Invitations (ADR 0012, ADR 0020). The link lifetime is a platform
 * security limit, set in .env, deliberately not a business setting
 * (ADR 0020 amendment). 1 to 168 hours, checked at boot.
 */

return [
    // How long an invitation link works. Resending issues a new link and
    // restarts the clock; the old link stops working.
    'ttl_hours' => (int) env('INVITATION_TTL_HOURS', 72),
];
