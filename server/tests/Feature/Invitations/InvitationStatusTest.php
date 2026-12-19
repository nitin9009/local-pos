<?php

declare(strict_types=1);

use App\Models\MemberInvitation;
use App\Models\TenantInvitation;
use Carbon\CarbonImmutable;

/*
 * An invitation's status. Until the queued job sends the email, it has no
 * token or expiry: it is being sent, not expired ("Expired · Expired on —"
 * right after sending, before this).
 */
it('is sending until the email goes, then pending, expired, accepted or revoked', function (MemberInvitation|TenantInvitation $invitation) {
    expect($invitation->status())->toBe('sending')
        ->and($invitation->isPending())->toBeFalse()
        ->and($invitation->isOpen())->toBeTrue();

    $invitation->send_count = 0;
    $invitation->issueToken(72);
    expect($invitation->status())->toBe('pending');

    $invitation->expires_at = CarbonImmutable::now()->subMinute();
    expect($invitation->status())->toBe('expired');

    $invitation->revoked_at = CarbonImmutable::now();
    expect($invitation->status())->toBe('revoked');

    $invitation->accepted_at = CarbonImmutable::now();
    expect($invitation->status())->toBe('accepted');
})->with([
    // Closures: Pest reads a dataset of model class names before the app boots.
    'member invitation' => fn () => new MemberInvitation,
    'owner invitation' => fn () => new TenantInvitation,
]);
