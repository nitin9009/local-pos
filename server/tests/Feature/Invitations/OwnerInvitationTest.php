<?php

declare(strict_types=1);

use App\Http\Middleware\InitializeTenantFromSession;
use App\Mail\InvitationMail;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Owner invitations (ADR 0012, ADR 0020): a Super Admin invites; accepting
 * creates the business with the invitee as owner. Signed, expiring, single
 * use, bound to the email; the token is stored only as a hash.
 */

beforeEach(function () {
    Mail::fake();
    $this->superAdmin = User::factory()->superAdmin()->withTwoFactor()->create();
});

/** Sends an owner invitation through the page and returns the emailed link. */
function inviteOwner(User $superAdmin, string $email = 'owner@example.com', string $business = 'Sharma Kirana'): string
{
    test()->actingAs($superAdmin)
        ->post(route('platform.invitations.store'), ['business_name' => $business, 'email' => $email])
        ->assertSessionHasNoErrors();

    $url = null;
    Mail::assertSent(InvitationMail::class, function (InvitationMail $mail) use ($email, &$url): bool {
        $url = $mail->url;

        return $mail->hasTo($email);
    });

    return (string) $url;
}

function signOut(): void
{
    auth()->guard('web')->logout();
    session()->flush();
}

it('emails a signed link and stores only a hash of the token', function () {
    $url = inviteOwner($this->superAdmin);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $invitation = TenantInvitation::query()->sole();
    expect($url)->toContain('/invitations/business/'.$invitation->id)
        ->and($query)->toHaveKeys(['token', 'expires', 'signature'])
        ->and($invitation->token_hash)->toBe(hash('sha256', $query['token']))
        ->and($invitation->status())->toBe('pending');

    // The token is in no audit entry and in no queued job.
    $logged = DB::select('SELECT new_values::text AS v, context::text AS c FROM public.platform_audit_log WHERE subject_id = ?', [$invitation->id]);
    expect(implode(' ', array_map(fn ($row) => $row->v.$row->c, $logged)))->not->toContain($query['token'])
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('lets someone new accept: their account, the business and its owner in one go', function () {
    $url = inviteOwner($this->superAdmin);
    signOut();

    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/accept-invitation')
        ->where('mode', 'register')
        ->where('invitation.business', 'Sharma Kirana'));

    $this->post($url, ['name' => 'Asha Sharma', 'password' => 'a long new password 2026', 'password_confirmation' => 'a long new password 2026'])
        ->assertRedirect(route('dashboard'));

    $owner = User::query()->where('email', 'owner@example.com')->sole();
    $tenant = Tenant::query()->where('name', 'Sharma Kirana')->sole();
    $this->assertAuthenticatedAs($owner);
    expect($owner->email_verified_at)->not->toBeNull()
        ->and(session(InitializeTenantFromSession::SESSION_KEY))->toBe($tenant->id);

    app(TenantContext::class)->run($tenant, function () use ($owner) {
        $membership = Membership::query()->where('user_id', $owner->id)->with('assignments.role')->sole();
        expect($membership->is_owner)->toBeTrue()
            ->and($membership->assignments->first()?->role->system_key)->toBe('admin');
    });

    $invitation = TenantInvitation::query()->sole();
    expect($invitation->status())->toBe('accepted')
        ->and($invitation->token_hash)->toBeNull()
        ->and($invitation->created_tenant_id)->toBe($tenant->id);

    // Two-factor sign-in is the owner's choice (ADR 0027): straight in.
    expect($this->get(route('dashboard'))->isRedirect(route('security.edit')))->toBeFalse();

    // The Tenants page says when it was accepted, not when the link expires.
    signOut();
    $this->actingAs($this->superAdmin)->get(route('platform.tenants.index'))->assertInertia(fn (Assert $page) => $page
        ->where('invitations.0.status', 'accepted')
        ->where('invitations.0.accepted_at', $invitation->accepted_at?->toIso8601String())
        ->where('invitations.0.revoked_at', null));
});

it('works once only', function () {
    $url = inviteOwner($this->superAdmin);
    signOut();
    $this->post($url, ['name' => 'Asha', 'password' => 'a long new password 2026', 'password_confirmation' => 'a long new password 2026']);
    signOut();

    // The same link again: refused before anything else is checked.
    $this->post($url, ['name' => 'Again', 'password' => 'a long new password 2026', 'password_confirmation' => 'a long new password 2026'])
        ->assertSessionHasErrors('invitation');
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('mode', 'invalid'));
    expect(Tenant::query()->where('name', 'Sharma Kirana')->count())->toBe(1);
});

it('rejects an altered or expired link', function () {
    $url = inviteOwner($this->superAdmin);
    signOut();

    $this->get(str_replace('token=', 'token=x', $url))->assertForbidden();

    $this->travel(73)->hours();
    $this->get($url)->assertForbidden();
});

it('stops the old link when the invitation is sent again, and every link when revoked', function () {
    $first = inviteOwner($this->superAdmin);
    $invitation = TenantInvitation::query()->sole();

    $this->actingAs($this->superAdmin)->post(route('platform.invitations.resend', $invitation->id))->assertSessionHasNoErrors();
    $links = [];
    Mail::assertSent(InvitationMail::class, function (InvitationMail $mail) use (&$links): bool {
        $links[] = $mail->url;

        return true;
    });
    $second = end($links);

    signOut();
    $this->get($first)->assertInertia(fn (Assert $page) => $page->where('mode', 'invalid'));
    $this->get($second)->assertInertia(fn (Assert $page) => $page->where('mode', 'register'));

    $this->actingAs($this->superAdmin)->post(route('platform.invitations.revoke', $invitation->id))->assertSessionHasNoErrors();
    signOut();
    $this->get($second)->assertInertia(fn (Assert $page) => $page->where('mode', 'invalid'));
});

it('sends someone with an account to log in first, then brings them back', function () {
    User::factory()->create(['email' => 'owner@example.com']);
    $url = inviteOwner($this->superAdmin);
    signOut();

    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('mode', 'sign-in'));
    expect(session('url.intended'))->toContain('/invitations/business/'.TenantInvitation::query()->sole()->id);

    $this->post($url)->assertRedirect(route('login'));
    expect(Tenant::query()->where('name', 'Sharma Kirana')->exists())->toBeFalse();
});

it('refuses someone signed in with another address', function () {
    $url = inviteOwner($this->superAdmin);
    $someoneElse = User::factory()->create();

    $this->actingAs($someoneElse)->get($url)->assertInertia(fn (Assert $page) => $page->where('mode', 'wrong-user'));
    $this->actingAs($someoneElse)->post($url)->assertSessionHasErrors('invitation');
    expect(Tenant::query()->where('name', 'Sharma Kirana')->exists())->toBeFalse();
});

it('lets only a Super Admin invite owners, and refuses a second open invitation', function () {
    $admin = User::factory()->create();
    $this->actingAs($admin)->get(route('platform.tenants.index'))->assertForbidden();
    $this->actingAs($admin)->post(route('platform.invitations.store'), ['business_name' => 'X', 'email' => 'x@example.com'])->assertForbidden();

    inviteOwner($this->superAdmin, 'twice@example.com');
    $this->actingAs($this->superAdmin)
        ->post(route('platform.invitations.store'), ['business_name' => 'Again', 'email' => 'Twice@Example.com'])
        ->assertSessionHasErrors('email');
});

it('shows the Super Admin businesses and invitations', function () {
    inviteOwner($this->superAdmin, 'listed@example.com', 'Listed Shop');

    $this->actingAs($this->superAdmin)->get(route('platform.tenants.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('platform/tenants')
            ->where('invitations.0.email', 'listed@example.com')
            ->where('invitations.0.status', 'pending')
            ->where('invitations.0.open', true));

    $this->actingAs($this->superAdmin)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('navigation.1.href', '/platform/tenants'));
});
