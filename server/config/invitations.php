<?php

declare(strict_types=1);

/*
 * Invitations (ADR 0012, ADR 0020). A platform setting until the typed
 * settings framework (PR-10) takes it over.
 */

return [
    // How long an invitation link works. Resending issues a new link and
    // restarts the clock; the old link stops working.
    'ttl_hours' => (int) env('INVITATION_TTL_HOURS', 72),
];
