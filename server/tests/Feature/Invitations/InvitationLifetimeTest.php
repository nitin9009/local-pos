<?php

declare(strict_types=1);

use App\Invitations\OwnerInvitations;

/*
 * The invitation link lifetime (ADR 0020 amendment): a platform security
 * limit in .env, 1 to 168 hours, checked at boot. Not a business setting.
 */

it('accepts a whole number of hours from 1 to 168', function (int $hours) {
    config(['invitations.ttl_hours' => $hours]);

    OwnerInvitations::assertSafeConfiguration();

    expect(OwnerInvitations::ttlHours())->toBe($hours);
})->with([1, 72, 168]);

it('refuses to boot with a lifetime outside the range, or not a whole number', function (mixed $hours) {
    config(['invitations.ttl_hours' => $hours]);

    expect(fn () => OwnerInvitations::assertSafeConfiguration())->toThrow(LogicException::class, 'INVITATION_TTL_HOURS must be a whole number of hours from 1 to 168');
})->with([
    'zero, as a typo reads' => 0,
    'negative' => -1,
    'over a week' => 169,
    'months' => 2160,
    'a string' => '72',
]);

it('boots with the shipped default of 72 hours', function () {
    expect(config('invitations.ttl_hours'))->toBe(72);
});

it('is not a business setting', function () {
    expect(array_filter(array_keys(config('settings.definitions')), fn (string $key): bool => str_contains($key, 'invitation')))->toBe([]);
});
