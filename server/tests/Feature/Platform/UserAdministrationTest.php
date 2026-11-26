<?php

declare(strict_types=1);

use App\Models\User;
use App\Platform\Users\LastActiveSuperAdmin;
use App\Platform\Users\UserAdministration;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * Users are deactivated, never deleted, and the platform always keeps one
 * active Super Admin (ADR 0018). Enforced in UserAdministration, with the
 * active Super Admins locked while it checks.
 */

beforeEach(function () {
    $this->users = app(UserAdministration::class);

    // Only the Super Admins this test creates count (rolled back afterwards).
    DB::table('users')->where('is_super_admin', true)->whereNull('deactivated_at')->update(['deactivated_at' => now()]);

    $this->superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();
});

function lastUserEntry(string $userId, string $action): ?object
{
    return DB::selectOne('SELECT actor_type, actor_id, context FROM public.platform_audit_log WHERE subject_id = ? AND action = ? ORDER BY seq DESC LIMIT 1', [$userId, $action]);
}

it('deactivates a user, ends their sessions and audits it with the reason', function () {
    $user = User::factory()->create();
    DB::table('sessions')->insert(['id' => 'session-of-the-user', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

    $this->users->deactivate($user, $this->superAdmin, 'Left the business');

    expect($user->fresh()?->deactivated_at)->not->toBeNull()
        ->and($user->isActive())->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $user->id)->count())->toBe(0);

    $entry = lastUserEntry($user->id, 'user.deactivated');
    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_id)->toBe($this->superAdmin->id)
        ->and(json_decode($entry->context, true)['reason'])->toBe('Left the business');

    $this->users->reactivate($user, $this->superAdmin, 'Came back');
    expect($user->fresh()?->isActive())->toBeTrue()
        ->and(lastUserEntry($user->id, 'user.reactivated'))->not->toBeNull();
});

it('refuses to deactivate or demote the last active Super Admin', function () {
    expect(fn () => $this->users->deactivate($this->superAdmin, $this->superAdmin, 'Leaving'))
        ->toThrow(LastActiveSuperAdmin::class, 'last active Super Admin')
        ->and(fn () => $this->users->revokeSuperAdmin($this->superAdmin, $this->superAdmin, 'Stepping down'))
        ->toThrow(LastActiveSuperAdmin::class, 'last active Super Admin');

    $fresh = $this->superAdmin->fresh();
    expect($fresh?->is_super_admin)->toBeTrue()
        ->and($fresh?->isActive())->toBeTrue();
});

it('allows it once another Super Admin is active, and then protects the new last one', function () {
    $second = User::factory()->create();
    $this->users->grantSuperAdmin($second, $this->superAdmin, 'Second operator');
    expect($second->fresh()?->is_super_admin)->toBeTrue();

    $this->users->revokeSuperAdmin($this->superAdmin, $second, 'Handover');
    expect($this->superAdmin->fresh()?->is_super_admin)->toBeFalse();

    expect(fn () => $this->users->deactivate($second, $second, 'x'))->toThrow(LastActiveSuperAdmin::class);
});

it('does not count a deactivated Super Admin as the one that remains', function () {
    $second = User::factory()->superAdmin()->create();
    $this->users->deactivate($second, $this->superAdmin, 'On leave');

    expect(fn () => $this->users->revokeSuperAdmin($this->superAdmin, $this->superAdmin, 'x'))->toThrow(LastActiveSuperAdmin::class);
});

it('lets only an active Super Admin administer users', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    expect(fn () => $this->users->deactivate($other, $user, 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->users->grantSuperAdmin($user, $user, 'x'))->toThrow(AuthorizationException::class);

    $retired = User::factory()->superAdmin()->create();
    $this->users->deactivate($retired, $this->superAdmin, 'Left');
    expect(fn () => $this->users->deactivate($other, $retired->fresh() ?? $retired, 'x'))->toThrow(AuthorizationException::class);
});

it('needs a reason, and never makes a deactivated user a Super Admin', function () {
    $user = User::factory()->create();

    expect(fn () => $this->users->deactivate($user, $this->superAdmin, '  '))->toThrow(InvalidArgumentException::class, 'reason');

    $this->users->deactivate($user, $this->superAdmin, 'Left');
    expect(fn () => $this->users->grantSuperAdmin($user, $this->superAdmin, 'x'))->toThrow(InvalidArgumentException::class, 'Reactivate');
});

it('never deletes a user, in code or in the database', function () {
    $user = User::factory()->create();

    expect(fn () => $user->delete())->toThrow(LogicException::class, 'never deleted');

    expectSqlState('42501', fn () => DB::delete('DELETE FROM public.users WHERE id = ?', [$user->id]));

    expect($user->fresh())->not->toBeNull();
});

it('stops a deactivated user signing in, with the same error as a wrong password', function () {
    $user = User::factory()->create();
    $this->users->deactivate($user, $this->superAdmin, 'Left');

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $deactivatedError = sessionError('email');
    $this->assertGuest();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong password'])
        ->assertSessionHasErrors('email');
    expect(sessionError('email'))->toBe($deactivatedError);

    $this->users->reactivate($user, $this->superAdmin, 'Back');
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
});

it('ends a signed-in session at the next request once the user is deactivated', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    $this->users->deactivate($user, $this->superAdmin, 'Left');

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});
