<?php

declare(strict_types=1);

use App\Authorization\RoleService;
use App\Mail\InvitationMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Member invitations (ADR 0020): checked like giving the role, at sending
 * and again at acceptance; kept to their business by row-level security.
 */

beforeEach(function () {
    Mail::fake();
    $this->tenant = tenantWithRoles('Gupta Stores');
    $this->context = app(TenantContext::class);

    [$this->company, $this->branch, $this->otherBranch] = $this->context->run($this->tenant, function () {
        $company = Company::factory()->create();

        return [
            $company,
            Branch::factory()->create(['company_id' => $company->id]),
            Branch::factory()->create(['company_id' => $company->id]),
        ];
    });

    $this->admin = User::factory()->withTwoFactor()->create();
    $this->context->run($this->tenant, fn () => giveRole($this->admin, 'admin'));
    $this->managerRole = $this->context->run($this->tenant, fn () => Role::query()->where('system_key', 'manager')->firstOrFail());
});

/** Invites through the page as $inviter and returns the emailed link. */
function inviteMember(User $inviter, string $email, Role $role, ?string $branchId = null): string
{
    test()->actingAs($inviter)
        ->post(route('people.invitations.store'), array_filter(['email' => $email, 'role_id' => $role->id, 'branch_id' => $branchId]))
        ->assertSessionHasNoErrors();

    $url = null;
    Mail::assertSent(InvitationMail::class, function (InvitationMail $mail) use ($email, &$url): bool {
        if ($mail->hasTo($email)) {
            $url = $mail->url;
        }

        return true;
    });

    return (string) $url;
}

function leave(): void
{
    auth()->guard('web')->logout();
    session()->flush();
}

it('invites a new person into a branch, and they join with that role', function () {
    $url = inviteMember($this->admin, 'ravi@example.com', $this->managerRole, $this->branch->id);
    expect($url)->toContain('/invitations/'.$this->tenant->id.'/');
    leave();

    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('mode', 'register')
        ->where('invitation.business', 'Gupta Stores')
        ->where('invitation.role', 'Manager'));

    $this->post($url, ['name' => 'Ravi', 'password' => 'a long new password 2026', 'password_confirmation' => 'a long new password 2026'])
        ->assertRedirect(route('dashboard'));

    $ravi = User::query()->where('email', 'ravi@example.com')->sole();
    $this->context->run($this->tenant, function () use ($ravi) {
        $membership = Membership::query()->where('user_id', $ravi->id)->with('assignments')->sole();
        expect($membership->assignments->sole()->branch_id)->toBe($this->branch->id)
            ->and(Gate::forUser($ravi)->allows('stock.adjust', $this->branch))->toBeTrue()
            ->and(Gate::forUser($ravi)->allows('stock.adjust', $this->otherBranch))->toBeFalse();

        $joined = DB::selectOne("SELECT actor_id, context::text AS context FROM public.audit_log WHERE action = 'membership.created' ORDER BY seq DESC LIMIT 1");
        expect($joined->actor_id)->toBe($ravi->id)
            ->and($joined->context)->toContain(MemberInvitation::query()->sole()->id);
    });

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('tenant.name', 'Gupta Stores'));
});

it('lets a branch user manager invite only below their level, in their branch', function () {
    $branchManager = User::factory()->create();
    $this->context->run($this->tenant, function () use ($branchManager) {
        giveRole($branchManager, 'manager', $this->branch);
        $usersRole = app(RoleService::class)->create($this->admin, 'Branch user manager', 3, Role::SCOPE_BRANCH, ['users.view', 'users.manage'], roleLimits());
        giveRole($branchManager, $usersRole, $this->branch);
        $this->helperRole = app(RoleService::class)->create($this->admin, 'Stock helper', 4, Role::SCOPE_BRANCH, ['stock.view'], roleLimits());
    });

    inviteMember($branchManager, 'helper@example.com', $this->helperRole, $this->branch->id);

    $this->actingAs($branchManager)
        ->post(route('people.invitations.store'), ['email' => 'far@example.com', 'role_id' => $this->helperRole->id, 'branch_id' => $this->otherBranch->id])
        ->assertSessionHasErrors('role_id');

    $this->actingAs($branchManager)
        ->post(route('people.invitations.store'), ['email' => 'peer@example.com', 'role_id' => $this->managerRole->id, 'branch_id' => $this->branch->id])
        ->assertSessionHasErrors('role_id');
});

it('needs users.manage to see or send invitations', function () {
    $cashierLike = User::factory()->create();
    $this->context->run($this->tenant, fn () => giveRole($cashierLike, 'inventory'));

    $this->actingAs($cashierLike)->get(route('people.invitations.index'))->assertForbidden();
    $this->actingAs($cashierLike)->post(route('people.invitations.store'), ['email' => 'x@example.com', 'role_id' => $this->managerRole->id])->assertForbidden();
});

it('checks the inviter again at acceptance, and keeps no account if it fails', function () {
    $url = inviteMember($this->admin, 'late@example.com', $this->managerRole, $this->branch->id);

    // The inviter loses access before the invitation is accepted.
    $this->context->run($this->tenant, function () {
        $membership = Membership::query()->where('user_id', $this->admin->id)->sole();
        $membership->status = Membership::STATUS_DEACTIVATED;
        $membership->save();
    });
    leave();

    $this->post($url, ['name' => 'Late', 'password' => 'a long new password 2026', 'password_confirmation' => 'a long new password 2026'])
        ->assertSessionHasErrors('invitation');

    expect(User::query()->where('email', 'late@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

it('refuses someone who already belongs, and a second open invitation', function () {
    $member = User::factory()->create(['email' => 'member@example.com']);
    $this->context->run($this->tenant, fn () => giveRole($member, 'inventory'));

    $this->actingAs($this->admin)
        ->post(route('people.invitations.store'), ['email' => 'member@example.com', 'role_id' => $this->managerRole->id, 'branch_id' => $this->branch->id])
        ->assertSessionHasErrors('email');

    inviteMember($this->admin, 'once@example.com', $this->managerRole, $this->branch->id);
    $this->actingAs($this->admin)
        ->post(route('people.invitations.store'), ['email' => 'once@example.com', 'role_id' => $this->managerRole->id, 'branch_id' => $this->branch->id])
        ->assertSessionHasErrors('email');
});

it('keeps an invitation to its own business', function () {
    $url = inviteMember($this->admin, 'ravi@example.com', $this->managerRole, $this->branch->id);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $invitation = $this->context->run($this->tenant, fn () => MemberInvitation::query()->sole());

    // Another business's ID, correctly signed: the invitation isn't there.
    $other = tenantWithRoles('Other shop');
    $forged = URL::temporarySignedRoute('invitations.member.show', now()->addHour(), [
        'tenant' => $other->id,
        'invitation' => $invitation->id,
        'token' => $query['token'],
    ]);
    leave();

    $this->get($forged)->assertInertia(fn (Assert $page) => $page->where('mode', 'invalid'));

    // Swapping the business in the real link breaks its signature.
    $this->get(str_replace($this->tenant->id, $other->id, $url))->assertForbidden();
});

it('lists sent invitations with their status', function () {
    inviteMember($this->admin, 'listed@example.com', $this->managerRole, $this->branch->id);

    $this->actingAs($this->admin)->get(route('people.invitations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('people/invitations')
            ->where('invitations.0.email', 'listed@example.com')
            ->where('invitations.0.status', 'pending')
            ->has('roles'));
});
