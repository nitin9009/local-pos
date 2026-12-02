<?php

declare(strict_types=1);

use App\Models\Membership;
use App\Models\Notice;
use App\Models\User;
use App\Notices\Notices;
use App\Tenancy\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * In-app notices (ADR 0023 amendment): each member sees and marks only
 * their own; the bell shows the unread count inside a business; old
 * notices are pruned.
 */

beforeEach(function () {
    $this->tenant = tenantWithRoles('Notice shop');
    $this->context = app(TenantContext::class);
    $this->admin = User::factory()->withTwoFactor()->create();
    $this->otherAdmin = User::factory()->withTwoFactor()->create();

    $this->context->run($this->tenant, function () {
        giveRole($this->admin, 'admin', owner: true);
        giveRole($this->otherAdmin, 'admin');
        app(Notices::class)->toAdmins(Notices::CASHIER_LOCKOUTS, ['name' => 'Chhaya Cashier', 'locks' => 3, 'membership_id' => null]);
    });
});

function noticeOf(User $user): Notice
{
    return app(TenantContext::class)->run(test()->tenant, fn () => Notice::query()
        ->where('membership_id', Membership::query()->where('user_id', $user->id)->value('id'))
        ->sole());
}

it('notifies every Admin, and shows each their own notices with the unread count', function () {
    $this->actingAs($this->admin)->get(route('notices.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('notices/index')
            ->has('notices', 1)
            ->where('notices.0.kind', 'cashier.pin_lockouts')
            ->where('notices.0.data.name', 'Chhaya Cashier')
            ->where('notices.0.read', false)
            ->where('notices', fn ($notices) => collect($notices)->pluck('id')->doesntContain(noticeOf($this->otherAdmin)->id))
            ->where('notices.0.id', noticeOf($this->admin)->id));

    // Deferred: not in the page itself, then 1 when the bell asks.
    $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->missing('noticeBell')
        ->loadDeferredProps('bell', fn (Assert $bell) => $bell->where('noticeBell.unread', 1)));

    // The Notices page's own list doesn't hide the bell's count.
    $this->actingAs($this->admin)->get(route('notices.index'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('bell', fn (Assert $bell) => $bell->where('noticeBell.unread', 1)));
});

it('marks one or all of your own notices read, never someone else\'s', function () {
    $this->actingAs($this->admin)->post(route('notices.read', noticeOf($this->otherAdmin)->id))->assertRedirect();
    expect(noticeOf($this->otherAdmin)->read_at)->toBeNull();

    $this->actingAs($this->admin)->post(route('notices.read', noticeOf($this->admin)->id))->assertRedirect();
    expect(noticeOf($this->admin)->read_at)->not->toBeNull();

    $this->actingAs($this->otherAdmin)->post(route('notices.read-all'))->assertRedirect();
    expect(noticeOf($this->otherAdmin)->read_at)->not->toBeNull();

    $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('bell', fn (Assert $bell) => $bell->where('noticeBell.unread', 0)));
});

it('shows no bell outside a business', function () {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('bell', fn (Assert $bell) => $bell->where('noticeBell', null)));
});

it('refuses unknown kinds', function () {
    $this->context->run($this->tenant, fn () => app(Notices::class)->toAdmins('made.up', []));
})->throws(InvalidArgumentException::class);

it('deletes notices older than 90 days', function () {
    $this->travel(91)->days();
    $this->context->run($this->tenant, fn () => app(Notices::class)->toAdmins(Notices::CASHIER_LOCKOUTS, ['name' => 'Recent', 'locks' => 3, 'membership_id' => null]));

    $this->artisan('notices:prune')->expectsOutputToContain('Deleted 2 notice(s)')->assertSuccessful();

    expect($this->context->run($this->tenant, fn () => Notice::query()->pluck('data')->pluck('name')->all()))->toBe(['Recent', 'Recent']);
});
