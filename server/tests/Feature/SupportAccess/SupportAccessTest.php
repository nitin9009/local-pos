<?php

declare(strict_types=1);

use App\Audit\Actor;
use App\Http\Middleware\InitializeTenantFromSession;
use App\Http\Middleware\SupportModeGuard;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\SupportElevation;
use App\Models\SupportSession;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use App\SupportAccess\StepUp;
use App\SupportAccess\SupportAccess;
use App\SupportAccess\SupportContext;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Support\SteppingGoogle2FA;

/*
 * Super Admin support access (ADR 0024): the owner approves, a password
 * and TOTP step-up to enter, read-only unless write access is approved
 * separately, every request in the business's own chain, ended or expired
 * on time, and told to the owner.
 */

beforeEach(function () {
    // An authenticator clock the test moves on between step-ups (nextCodeStep()).
    $this->app->instance(Google2FA::class, new SteppingGoogle2FA);
    $this->app->forgetInstance(TwoFactorAuthenticationProvider::class);

    $this->tenant = tenantWithRoles('Help shop');
    $this->context = app(TenantContext::class);
    $this->owner = User::factory()->withTwoFactor()->create(['name' => 'Asha Owner']);
    $this->admin = User::factory()->withTwoFactor()->create(['name' => 'Bina Admin']);

    $this->secret = app(TwoFactorAuthenticationProvider::class)->generateSecretKey();
    $this->superAdmin = User::factory()->superAdmin()->create([
        'name' => 'Sam Support',
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['spare-code'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $this->context->run($this->tenant, function () {
        giveRole($this->owner, 'admin', owner: true);
        $this->adminMembership = giveRole($this->admin, 'admin');
    });
});

/**
 * The authenticator code for the current 30-second window, or a
 * neighbouring one: Fortify refuses a code used before, so two step-ups
 * within one window need different codes.
 */
/**
 * The next 30-second step, as a person waits for the next code: Fortify
 * refuses a code from the step it last accepted, or an earlier one.
 */
function nextCodeStep(): void
{
    $totp = app(Google2FA::class);

    if (! $totp instanceof SteppingGoogle2FA) {
        throw new RuntimeException('The authenticator clock is not the test\'s own (see beforeEach).');
    }

    $totp->nextStep();
}

function supportCode(int $window = 0): string
{
    $totp = app(Google2FA::class);

    return $totp->oathTotp(test()->secret, $totp->getTimestamp() + $window);
}

function requestSupport(int $minutes = 60): SupportSession
{
    return app(SupportAccess::class)->request(test()->superAdmin, test()->tenant, 'Checking the GST report totals for the owner', $minutes);
}

function approveSupport(SupportSession $session): SupportSession
{
    return app(TenantContext::class)->run(test()->tenant, fn () => app(SupportAccess::class)->approve(test()->owner, SupportSession::query()->findOrFail($session->id)));
}

/** Requests, approves, steps up and enters, as the Super Admin. */
function enterSupport(): SupportSession
{
    $session = approveSupport(requestSupport());

    test()->actingAs(test()->superAdmin)->post(route('platform.support.step-up'), ['password' => 'password', 'code' => supportCode()])->assertSessionHasNoErrors();
    test()->post(route('platform.support.enter', ['tenant' => test()->tenant->id, 'session' => $session->id]))->assertRedirect(route('dashboard'));

    return $session;
}

/** @return list<string> */
function ownerNoticeKinds(): array
{
    return app(TenantContext::class)->run(test()->tenant, fn () => Notice::query()
        ->where('membership_id', Membership::query()->where('user_id', test()->owner->id)->value('id'))
        ->orderBy('created_at')
        ->pluck('kind')
        ->all());
}

/** @return list<string> */
function tenantActions(): array
{
    return app(TenantContext::class)->run(test()->tenant, fn () => DB::table('audit_log')->orderBy('seq')->pluck('action')->all());
}

it('asks the owner, records it in both chains, and tells the owner', function () {
    $this->actingAs($this->superAdmin)
        ->post(route('platform.support.store', $this->tenant->id), ['reason' => 'Checking the GST report totals for the owner', 'minutes' => 60])
        ->assertSessionHasNoErrors();

    $this->context->run($this->tenant, function () {
        $session = SupportSession::query()->sole();
        $entry = DB::table('audit_log')->where('action', 'support.requested')->sole();

        expect($session->status)->toBe(SupportSession::STATUS_REQUESTED)
            ->and($session->requested_by)->toBe($this->superAdmin->id)
            ->and($entry->actor_type)->toBe('support')
            ->and($entry->actor_id)->toBe($this->superAdmin->id);
    });

    expect(DB::table('platform_audit_log')->where('action', 'support.requested')->where('subject_id', $this->tenant->id)->exists())->toBeTrue()
        ->and(ownerNoticeKinds())->toBe(['support.requested']);
});

it('keeps support requests to Super Admins', function () {
    $this->actingAs($this->owner)
        ->post(route('platform.support.store', $this->tenant->id), ['reason' => 'Checking the GST report totals for the owner', 'minutes' => 60])
        ->assertForbidden();
});

it('allows one open request per business, and 3 in 24 hours', function () {
    $deny = fn (SupportSession $session) => $this->context->run($this->tenant, fn () => app(SupportAccess::class)->deny($this->owner, SupportSession::query()->findOrFail($session->id), 'Not today'));

    $first = requestSupport();
    expect(fn () => requestSupport())->toThrow(InvalidArgumentException::class, 'already has a support request or session open');

    $deny($first);
    $deny(requestSupport());
    $deny(requestSupport());

    expect(fn () => requestSupport())->toThrow(InvalidArgumentException::class, 'too many support requests');
});

it('lets only the owner approve, after a password confirmation', function () {
    $session = requestSupport();

    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('support-access.approve', $session->id))
        ->assertSessionHasErrors('support');
    expect(sessionError('support'))->toBe('Only the business owner can approve or deny support access.');

    $this->flushSession();
    $this->actingAs($this->owner)->post(route('support-access.approve', $session->id))->assertRedirect(route('password.confirm'));

    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('support-access.approve', $session->id))
        ->assertSessionHasNoErrors();

    $approved = $this->context->run($this->tenant, fn () => SupportSession::query()->findOrFail($session->id));
    expect($approved->status)->toBe(SupportSession::STATUS_APPROVED)
        ->and($approved->approved_by)->toBe($this->owner->id)
        ->and(now()->diffInMinutes($approved->access_until))->toEqualWithDelta(60, 0.1);
});

it('needs a fresh password and authenticator code to enter, each used once', function () {
    $session = approveSupport(requestSupport());
    $enter = fn () => $this->actingAs($this->superAdmin)->post(route('platform.support.enter', ['tenant' => $this->tenant->id, 'session' => $session->id]));

    $enter()->assertSessionHasErrors('support');
    expect(sessionError('support'))->toBe('Confirm your password and code first.');

    $this->actingAs($this->superAdmin)->post(route('platform.support.step-up'), ['password' => 'password', 'code' => '000000'])->assertSessionHasErrors('code');
    $this->actingAs($this->superAdmin)->post(route('platform.support.step-up'), ['password' => 'wrong-password', 'code' => supportCode()])->assertSessionHasErrors('code');
    expect(DB::table('platform_audit_log')->where('action', 'support.step_up_failed')->count())->toBe(2);

    $code = supportCode();
    $this->actingAs($this->superAdmin)->post(route('platform.support.step-up'), ['password' => 'password', 'code' => $code])->assertSessionHasNoErrors();
    // The same code can't be used twice.
    $this->actingAs($this->superAdmin)->post(route('platform.support.step-up'), ['password' => 'password', 'code' => $code])->assertSessionHasErrors('code');

    $enter()->assertRedirect(route('dashboard'));
    expect(session(InitializeTenantFromSession::SUPPORT_KEY))->toBe($session->id)
        ->and(session(StepUp::SESSION_KEY))->toBeNull()
        ->and(tenantActions())->toContain('support.entered')
        ->and(ownerNoticeKinds())->toContain('support.entered');
});

it('reads but never writes in read-only support, and records every request', function () {
    enterSupport();

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('support.read_only', true)
        ->where('tenant.name', 'Help shop'));
    $this->get(route('people.index'))->assertOk();
    $this->get(route('roles.index'))->assertOk();
    $this->post(route('people.deactivate', $this->adminMembership->id), ['reason' => 'x'])->assertForbidden();
    $this->get(route('support-access.index'))->assertForbidden();

    $this->context->run($this->tenant, function () {
        $routes = DB::table('audit_log')->where('action', 'support.access')->orderBy('seq')->get()
            ->map(fn (object $entry): ?string => json_decode((string) $entry->context, true)['route'] ?? null)->all();

        expect($routes)->toBe(['dashboard', 'people.index', 'roles.index', 'people.deactivate', 'support-access.index']);
    });
});

it('reads settings but never changes them in support mode', function () {
    // The write allowlist is empty, so settings.manage is never granted.
    expect(config('support.write_permissions'))->not->toContain('settings.manage');

    enterSupport();

    $this->get(route('business-settings.index'))->assertOk();
    $this->put(route('business-settings.update'), ['key' => 'billing.rounding', 'level' => 'tenant', 'value' => 'none'])->assertForbidden();
    $this->post(route('business-settings.reset'), ['key' => 'billing.rounding', 'level' => 'tenant'])->assertForbidden();
    $this->get(route('setup.show'))->assertForbidden();
    $this->post(route('setup.business'), ['name' => 'Changed', 'state_code' => '07'])->assertForbidden();
    $this->post(route('setup.invoice'), ['format' => '{SEQ:5}'])->assertForbidden();
    $this->post(route('setup.complete', 'printer'))->assertForbidden();

    $this->context->run($this->tenant, fn () => expect(DB::table('setting_values')->count())->toBe(0)
        ->and(DB::table('audit_log')->where('action', 'setting.changed')->count())->toBe(0));
});

it('writes the access entry before going read-only, and is read-write again after', function () {
    enterSupport();

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->get(route('people.index'))->assertOk();

    $audit = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO public.audit_log'));
    $readOnly = array_search(SupportModeGuard::READ_ONLY, $statements, true);
    $readWrite = array_search(SupportModeGuard::READ_WRITE, $statements, true);

    expect($audit)->toBeInt()
        ->and($readOnly)->toBeInt()
        ->and($readWrite)->toBeInt()
        ->and($audit)->toBeLessThan($readOnly)
        ->and($readOnly)->toBeLessThan($readWrite)
        // The page's own queries ran in between.
        ->and($readWrite - $readOnly)->toBeGreaterThan(1)
        // The next request on this connection starts read-write.
        ->and(DB::selectOne('SHOW default_transaction_read_only')->default_transaction_read_only)->toBe('off');
});

it('gives write access only after its own approval, for allowlisted permissions, and tells the owner when it is first used', function () {
    config(['support.write_permissions' => ['settings.manage']]);
    Route::middleware(['web', 'auth', 'tenant', 'can:settings.manage'])->post('test-support-write', fn () => response('written'));

    $session = enterSupport();
    $this->post('test-support-write')->assertForbidden();

    // Not without a fresh step-up, and only from the allowlist.
    $ask = fn (array $permissions) => $this->post(route('platform.support.elevations.store'), ['permissions' => $permissions, 'reason' => 'Fixing the invoice series setting for the owner', 'minutes' => 30]);
    $ask(['settings.manage'])->assertSessionHasErrors('support');
    nextCodeStep();
    $this->post(route('platform.support.step-up'), ['password' => 'password', 'code' => supportCode()])->assertSessionHasNoErrors();
    expect(session(StepUp::SESSION_KEY))->toBeInt();
    $ask(['users.manage'])->assertSessionHasErrors('support');
    expect(sessionError('support'))->toBe('Choose write permissions from the support list.')
        ->and(session(StepUp::SESSION_KEY))->toBeNull();
    nextCodeStep();
    $this->post(route('platform.support.step-up'), ['password' => 'password', 'code' => supportCode()])->assertSessionHasNoErrors();
    expect(session(StepUp::SESSION_KEY))->toBeInt();
    $ask(['settings.manage'])->assertSessionHasNoErrors();

    $elevation = $this->context->run($this->tenant, fn () => SupportElevation::query()->with('session.requester')->sole());
    $this->context->run($this->tenant, fn () => app(SupportAccess::class)->approveElevation($this->owner, $elevation));

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->post('test-support-write')->assertOk();
    expect($statements)->not->toContain(SupportModeGuard::READ_ONLY);

    $this->post('test-support-write')->assertOk();

    $used = $this->context->run($this->tenant, fn () => SupportElevation::query()->findOrFail($elevation->id));
    expect($used->first_used_at)->not->toBeNull()
        ->and(ownerNoticeKinds())->toContain('support.elevation_requested', 'support.elevation_approved', 'support.elevation_used')
        ->and(array_count_values(ownerNoticeKinds())['support.elevation_used'])->toBe(1)
        ->and($session->id)->toBe($used->support_session_id);
});

it('ends at once when the business ends it', function () {
    $session = enterSupport();

    $this->context->run($this->tenant, fn () => app(SupportAccess::class)->end($this->admin, SupportSession::query()->with('requester')->findOrFail($session->id)));

    $this->get(route('people.index'))
        ->assertRedirect(route('platform.support.show', $this->tenant->id))
        ->assertSessionHas(InitializeTenantFromSession::ENDED_KEY, 'Bina Admin at the business ended this support session.');
    expect(session(InitializeTenantFromSession::SUPPORT_KEY))->toBeNull()
        ->and(ownerNoticeKinds())->toContain('support.ended');
});

it('expires on time, and the scheduler records it and tells the owner', function () {
    $session = enterSupport();

    $this->travel(61)->minutes();

    $this->get(route('people.index'))
        ->assertRedirect(route('platform.support.show', $this->tenant->id))
        ->assertSessionHas(InitializeTenantFromSession::ENDED_KEY, 'This support session’s time ran out.');
    expect(session(InitializeTenantFromSession::SUPPORT_KEY))->toBeNull();

    $this->artisan('support:expire')->assertSuccessful();

    expect($this->context->run($this->tenant, fn () => SupportSession::query()->findOrFail($session->id)->status))->toBe(SupportSession::STATUS_EXPIRED)
        ->and(tenantActions())->toContain('support.expired')
        ->and(ownerNoticeKinds())->toContain('support.ended');
});

it('expires a request the owner never answered', function () {
    $session = requestSupport();

    $this->travel(25)->hours();
    $this->artisan('support:expire')->assertSuccessful();

    expect($this->context->run($this->tenant, fn () => SupportSession::query()->findOrFail($session->id)->status))->toBe(SupportSession::STATUS_EXPIRED);
});

it('leaves support mode without ending the window', function () {
    $session = enterSupport();

    $this->post(route('platform.support.leave'))->assertRedirect(route('platform.support.show', $this->tenant->id));

    expect(session(InitializeTenantFromSession::SUPPORT_KEY))->toBeNull()
        ->and($this->context->run($this->tenant, fn () => SupportSession::query()->findOrFail($session->id)->isOpen()))->toBeTrue();
});

it('can\'t use a session for another business', function () {
    enterSupport();
    $other = tenantWithRoles('Other shop');

    $this->withSession([InitializeTenantFromSession::SESSION_KEY => $other->id])->get(route('people.index'))
        ->assertRedirect(route('platform.support.show', $other->id))
        ->assertSessionHas(InitializeTenantFromSession::ENDED_KEY, 'Support access to that business has ended.');
    expect(session(InitializeTenantFromSession::SUPPORT_KEY))->toBeNull();
});

it('shows the business every session, with what was done in it', function () {
    $session = enterSupport();
    $this->get(route('people.index'));
    $this->get(route('roles.index'));

    $this->flushSession();
    $response = assertMaxQueries(30, fn () => $this->actingAs($this->owner)->get(route('support-access.index')));

    $response->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('support-access/index')
        ->where('isOwner', true)
        ->where('sessions.0.id', $session->id)
        ->where('sessions.0.status', 'open')
        ->where('sessions.0.requested_by', 'Sam Support')
        ->where('sessions.0.summary', ['pages' => 2, 'changes' => 0, 'denied' => 0]));

    $this->actingAs($this->owner)->get(route('support-access.show', $session->id))->assertInertia(fn (Assert $page) => $page
        ->component('support-access/show')
        ->where('entries', fn ($entries) => collect($entries)->where('action', 'support.access')->pluck('route')->values()->all() === ['people.index', 'roles.index']));

    // The Admins see, after the page loads, that support is working here.
    $this->actingAs($this->admin)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps('bell', fn (Assert $deferred) => $deferred->where('supportActivity.open.name', 'Sam Support')));
});

it('never carries support mode into another user\'s request on the same worker', function () {
    enterSupport();
    $this->get(route('people.index'))->assertOk();

    $this->flushSession();
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $this->actingAs($this->owner)->get(route('people.index'))->assertOk();

    expect($statements)->not->toContain(SupportModeGuard::READ_ONLY)
        ->and(app(SupportContext::class)->active())->toBeFalse();
});

it('limits step-ups on their own, not on a counter shared with other actions', function () {
    $session = approveSupport(requestSupport());
    $this->actingAs($this->superAdmin);

    // Other throttled actions don't use up the step-up allowance.
    foreach (range(1, 6) as $attempt) {
        $this->post(route('platform.support.enter', ['tenant' => $this->tenant->id, 'session' => $session->id]))->assertSessionHasErrors('support');
    }
    $this->post(route('platform.support.step-up'), ['password' => 'password', 'code' => supportCode()])->assertSessionHasNoErrors();

    foreach (range(1, 4) as $attempt) {
        $this->post(route('platform.support.step-up'), ['password' => 'wrong-password', 'code' => '000000']);
    }
    $this->post(route('platform.support.step-up'), ['password' => 'password', 'code' => supportCode(1)])->assertStatus(429);
});

it('shows each business\'s support status on the Tenants list from the platform chain only', function () {
    $status = function () {
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $tenant = collect($this->actingAs($this->superAdmin)->get(route('platform.tenants.index'))->assertOk()->viewData('page')['props']['tenants'])
            ->firstWhere('id', $this->tenant->id);

        // Never the business's own tables.
        expect(collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'support_sessions'))->all())->toBe([]);

        return $tenant['support'];
    };

    expect($status())->toBeNull();

    $session = requestSupport();
    expect($status()['status'])->toBe('pending');

    approveSupport($session);
    expect($status()['status'])->toBe('active')
        ->and(now()->diffInMinutes($status()['until']))->toEqualWithDelta(60, 0.1);

    $this->context->run($this->tenant, fn () => app(SupportAccess::class)->end($this->owner, SupportSession::query()->with('requester')->findOrFail($session->id)));
    expect($status())->toBeNull();
});

it('sends an Inertia visit to the support page as a full page load once the business ends the session', function () {
    $session = enterSupport();
    $this->context->run($this->tenant, fn () => app(SupportAccess::class)->end($this->owner, SupportSession::query()->with('requester')->findOrFail($session->id)));

    // 409 + X-Inertia-Location: the client loads the page in full, so the
    // old page and its support banner don't survive.
    $this->get(route('roles.index'), ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', route('platform.support.show', $this->tenant->id));

    $this->get(route('platform.support.show', $this->tenant->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/support')
        ->where('ended', 'Asha Owner at the business ended this support session.')
        ->where('business.name', 'Help shop')
        ->where('tenant', null)
        ->where('support', null));
    expect(session(InitializeTenantFromSession::SUPPORT_KEY))->toBeNull();
});

it('says when the Super Admin ended the session elsewhere, and answers a form post with 303', function () {
    $session = enterSupport();
    $this->context->run($this->tenant, fn () => app(SupportAccess::class)->end($this->superAdmin, SupportSession::query()->with('requester')->findOrFail($session->id)));

    $this->post(route('people.deactivate', $this->adminMembership->id), ['reason' => 'Left the shop in November'])
        ->assertStatus(303)
        ->assertRedirect(route('platform.support.show', $this->tenant->id))
        ->assertSessionHas(InitializeTenantFromSession::ENDED_KEY, 'You ended this support session.');

    expect($this->context->run($this->tenant, fn () => Membership::query()->findOrFail($this->adminMembership->id)->status))->toBe('active');
});

it('says when the business is no longer active', function () {
    enterSupport();
    app(TenantService::class)->suspend($this->tenant, Actor::system(), 'Suspended for this test');

    $this->get(route('dashboard'))
        ->assertRedirect(route('platform.support.show', $this->tenant->id))
        ->assertSessionHas(InitializeTenantFromSession::ENDED_KEY, 'That business is no longer active, so support access has ended.');
});

it('still signs out once the session has ended', function () {
    $session = enterSupport();
    $this->context->run($this->tenant, fn () => app(SupportAccess::class)->end($this->owner, SupportSession::query()->with('requester')->findOrFail($session->id)));

    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});

it('shows the platform sidebar, not a business, on a business\'s support page', function () {
    $this->actingAs($this->superAdmin)->get(route('platform.support.show', $this->tenant->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/support')
        ->where('business.name', 'Help shop')
        ->where('ended', null)
        // The shared prop that shows "Switch business (current: …)".
        ->where('tenant', null)
        ->where('navigation', fn ($items) => collect($items)->pluck('href')->contains(route('platform.tenants.index', absolute: false))
            && ! collect($items)->pluck('href')->contains(route('people.index', absolute: false))));
});

it('records each refused action as support.denied, without the request body, and counts them for the owner', function () {
    enterSupport();

    // Checks that only hide a button or a menu entry are not refused actions.
    $this->get(route('dashboard'))->assertOk();
    $this->put(route('business-settings.update'), ['key' => 'billing.rounding', 'level' => 'tenant', 'value' => 'none'])->assertForbidden();
    $this->get(route('support-access.index'))->assertForbidden();

    $denied = $this->context->run($this->tenant, fn () => DB::table('audit_log')->where('action', 'support.denied')->orderBy('seq')->get(['actor_type', 'actor_id', 'context']));

    expect($denied->map(fn (object $entry): array => json_decode((string) $entry->context, true))->all())->toEqual([
        ['method' => 'PUT', 'route' => 'business-settings.update', 'permission' => 'settings.manage'],
        ['method' => 'GET', 'route' => 'support-access.index', 'permission' => 'support.view'],
    ])
        ->and($denied->pluck('actor_type')->unique()->all())->toBe(['support'])
        ->and($denied->pluck('actor_id')->unique()->all())->toBe([$this->superAdmin->id]);

    $this->flushSession();
    $this->actingAs($this->owner)->get(route('support-access.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sessions.0.summary.denied', 2)
        ->where('sessions.0.summary.changes', 0));
});

it('says on both history lists who ended each session, or why it ran out, in the end-of-session words', function () {
    $latest = function (User $user, string $route): ?string {
        $this->flushSession();
        $url = $route === 'platform' ? route('platform.support.show', $this->tenant->id) : route('support-access.index');

        return $this->actingAs($user)->get($url)->assertOk()->viewData('page')['props']['sessions'][0]['end_note'];
    };
    $endAs = fn (User $user, SupportSession $session) => $this->context->run($this->tenant, fn () => app(SupportAccess::class)->end($user, SupportSession::query()->with('requester')->findOrFail($session->id)));

    // Ended by the owner.
    $endAs($this->owner, approveSupport(requestSupport()));
    expect($latest($this->superAdmin, 'platform'))->toBe('Asha Owner at the business ended this support session.')
        ->and($latest($this->owner, 'business'))->toBe('You ended this support session.')
        ->and($latest($this->admin, 'business'))->toBe('Asha Owner at the business ended this support session.');

    // Never answered. (A minute later, so the lists order it first.)
    $this->travel(1)->minutes();
    requestSupport();
    $this->travel(2)->days();
    expect($latest($this->owner, 'business'))->toBe('No one answered the request in time.');

    // Approved, and its time ran out (before or after support:expire marks it).
    approveSupport(requestSupport(60));
    $this->travel(61)->minutes();
    expect($latest($this->owner, 'business'))->toBe('This support session’s time ran out.');
    $this->artisan('support:expire')->assertSuccessful();
    expect($latest($this->superAdmin, 'platform'))->toBe('This support session’s time ran out.');

    // Ended by the Super Admin.
    $endAs($this->superAdmin, approveSupport(requestSupport()));
    expect($latest($this->owner, 'business'))->toBe('Sam Support ended this support session.')
        ->and($latest($this->superAdmin, 'platform'))->toBe('You ended this support session.');

    // Open: nothing to say yet.
    $this->travel(1)->minutes();
    approveSupport(requestSupport());
    expect($latest($this->owner, 'business'))->toBeNull();
});
