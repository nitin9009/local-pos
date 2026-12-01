<?php

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\AuditLogger;
use App\Audit\RequestContext;
use App\Authorization\Hierarchy;
use App\Authorization\MembershipService;
use App\Jobs\SendInvitation;
use App\Mail\InvitationMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Invitations to join the current business with one role (ADR 0020).
 *
 * Inviting is checked like assigning the role (Hierarchy): users.manage
 * where the role applies, a role below the inviter's level, permissions
 * and limits the inviter holds. The same check runs again at acceptance.
 * Every step is in the tenant's audit chain; the token never is.
 */
final class MemberInvitations
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly AuditLogger $audit,
        private readonly Hierarchy $hierarchy,
        private readonly MembershipService $memberships,
        private readonly TenantContext $tenants,
    ) {}

    public function invite(User $inviter, string $email, Role $role, Company|Branch|null $scope = null): MemberInvitation
    {
        $email = Str::lower(trim($email));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException((string) __('Enter a valid email address.'));
        }

        $this->assertCanInvite($inviter, $role, $scope);

        $member = User::query()->whereRaw('lower(email) = ?', [$email])->first();
        if ($member !== null && Membership::query()->where('user_id', $member->id)->where('status', Membership::STATUS_ACTIVE)->exists()) {
            throw new InvalidArgumentException((string) __('This person already belongs to this business. Give them the role from People instead.'));
        }

        $open = MemberInvitation::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();

        if ($open) {
            throw new InvalidArgumentException((string) __('This address already has an open invitation. Resend it instead.'));
        }

        return $this->db->connection()->transaction(function () use ($inviter, $email, $role, $scope): MemberInvitation {
            $invitation = MemberInvitation::query()->create([
                'email' => $email,
                'role_id' => $role->id,
                'company_id' => $scope instanceof Company ? $scope->id : null,
                'branch_id' => $scope instanceof Branch ? $scope->id : null,
                'invited_by' => $inviter->id,
            ]);

            $this->audit->record('member_invitation.created', $invitation, null, [
                'email' => $email,
                'role_id' => $role->id,
                'role' => $role->name,
                'company_id' => $invitation->company_id,
                'branch_id' => $invitation->branch_id,
            ], RequestContext::fromRequest(request()), Actor::user($inviter->id));

            SendInvitation::dispatch(SendInvitation::MEMBER, $invitation->id, app()->getLocale())->afterCommit();

            return $invitation;
        });
    }

    public function resend(User $actor, MemberInvitation $invitation): void
    {
        $this->assertCanManage($actor, $invitation);

        if (! $invitation->isOpen()) {
            throw new InvalidArgumentException((string) __('Only an invitation that is still open can be sent again.'));
        }

        $this->audit->record('member_invitation.resent', $invitation, null, null, RequestContext::fromRequest(request()), Actor::user($actor->id));

        SendInvitation::dispatch(SendInvitation::MEMBER, $invitation->id, app()->getLocale())->afterCommit();
    }

    public function revoke(User $actor, MemberInvitation $invitation): void
    {
        $this->assertCanManage($actor, $invitation);

        $this->db->connection()->transaction(function () use ($actor, $invitation): void {
            $locked = MemberInvitation::query()->lockForUpdate()->findOrFail($invitation->id);

            if (! $locked->isOpen()) {
                throw new InvalidArgumentException((string) __('This invitation was already accepted or revoked.'));
            }

            $locked->revoked_at = now()->toImmutable();
            $locked->token_hash = null;
            $locked->save();

            $this->audit->record('member_invitation.revoked', $locked, null, null, RequestContext::fromRequest(request()), Actor::user($actor->id));
        });
    }

    /**
     * Called by the SendInvitation job, inside the invitation's tenant.
     */
    public function deliver(string $invitationId, string $locale): void
    {
        $tenant = $this->tenants->current()
            ?? throw new LogicException('Member invitations are sent inside their tenant.');

        $sent = $this->db->connection()->transaction(function () use ($invitationId): ?array {
            $invitation = MemberInvitation::query()->with(['inviter', 'role'])->lockForUpdate()->find($invitationId);

            if ($invitation === null || ! $invitation->isOpen()) {
                return null;
            }

            $token = $invitation->issueToken(OwnerInvitations::ttlHours());
            $invitation->save();

            return [$invitation, $token];
        });

        if ($sent === null) {
            return;
        }

        [$invitation, $token] = $sent;

        $url = URL::temporarySignedRoute('invitations.member.show', $invitation->expires_at ?? now()->addHours(OwnerInvitations::ttlHours()), [
            'tenant' => $tenant->id,
            'invitation' => $invitation->id,
            'token' => $token,
        ]);

        Mail::to($invitation->email)->locale($locale)->send(new InvitationMail(
            $url,
            $tenant->name,
            $invitation->inviter->name ?? (string) config('app.name'),
            $invitation->role->isSystem() ? __($invitation->role->name, [], $locale) : $invitation->role->name,
            OwnerInvitations::ttlHours(),
        ));
    }

    /**
     * The invitation the link points at, in the current tenant, if the token is its current one.
     */
    public function find(string $invitationId, string $token): ?MemberInvitation
    {
        $invitation = Str::isUuid($invitationId)
            ? MemberInvitation::query()->with(['role', 'company', 'branch', 'inviter'])->find($invitationId)
            : null;

        return $invitation !== null && $invitation->matchesToken($token) ? $invitation : null;
    }

    /**
     * $user joins the current business with the invited role. Single use.
     */
    public function accept(string $invitationId, string $token, User $user): Membership
    {
        return $this->db->connection()->transaction(function () use ($invitationId, $token, $user): Membership {
            $invitation = MemberInvitation::query()->with(['role', 'company', 'branch', 'inviter'])->lockForUpdate()->find($invitationId);

            if ($invitation === null || ! $invitation->matchesToken($token) || ! $invitation->isPending()) {
                throw new InvalidInvitation((string) __('This invitation is no longer valid. Ask for a new one.'));
            }

            if (! $invitation->isFor($user->email)) {
                throw new InvalidInvitation((string) __('This invitation is for a different email address.'));
            }

            $inviter = $invitation->inviter
                ?? throw new InvalidInvitation((string) __('This invitation is no longer valid. Ask for a new one.'));

            $membership = $this->memberships->joinByInvitation($user, $inviter, $invitation->role, $invitation->scope(), [
                'invitation_id' => $invitation->id,
                'invited_by' => $inviter->id,
            ]);

            $invitation->accepted_at = now()->toImmutable();
            $invitation->accepted_user_id = $user->id;
            $invitation->token_hash = null;
            $invitation->save();

            $this->audit->record('member_invitation.accepted', $invitation, null, ['user_id' => $user->id], RequestContext::fromRequest(request()), Actor::user($user->id));

            return $membership;
        });
    }

    /**
     * Inviting someone is giving them a role: the same check (ADR 0018).
     */
    public function assertCanInvite(User $inviter, Role $role, Company|Branch|null $scope): void
    {
        $this->memberships->assertScopeFits($role, $scope);

        $newcomer = new Membership(['user_id' => (string) Str::uuid7()]);
        $newcomer->setRelation('assignments', MembershipRole::query()->getModel()->newCollection());

        $this->hierarchy->assertCanAssign($inviter, $newcomer, $role, $scope);
    }

    private function assertCanManage(User $actor, MemberInvitation $invitation): void
    {
        $this->assertCanInvite($actor, $invitation->role, $invitation->scope());
    }
}
