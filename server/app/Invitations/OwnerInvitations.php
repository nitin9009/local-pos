<?php

declare(strict_types=1);

namespace App\Invitations;

use App\Audit\Actor;
use App\Audit\PlatformAuditLogger;
use App\Audit\RequestContext;
use App\Authorization\MembershipService;
use App\Jobs\SendInvitation;
use App\Mail\InvitationMail;
use App\Models\Tenant;
use App\Models\TenantInvitation;
use App\Models\User;
use App\Platform\Tenants\TenantService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Invitations to own a new business (ADR 0012, ADR 0020). Only an active
 * Super Admin invites, resends and revokes. Accepting creates the tenant,
 * its system roles and the owner in one transaction, so an invitation
 * nobody accepts leaves no empty tenant behind. Every step is in the
 * platform audit chain; the token never is.
 */
final class OwnerInvitations
{
    /** The allowed range of INVITATION_TTL_HOURS (ADR 0020 amendment). */
    public const MIN_TTL_HOURS = 1;

    public const MAX_TTL_HOURS = 168;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly PlatformAuditLogger $audit,
        private readonly TenantService $tenants,
        private readonly MembershipService $memberships,
    ) {}

    public function invite(User $superAdmin, string $businessName, string $email): TenantInvitation
    {
        $this->assertSuperAdmin($superAdmin);
        $businessName = trim($businessName);
        $email = Str::lower(trim($email));

        if ($businessName === '' || mb_strlen($businessName) > 150) {
            throw new InvalidArgumentException((string) __('A business name must be 1 to 150 characters.'));
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException((string) __('Enter a valid email address.'));
        }

        $open = TenantInvitation::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            // Not sent yet (no expiry yet) counts as open too.
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();

        if ($open) {
            throw new InvalidArgumentException((string) __('This address already has an open invitation. Resend it instead.'));
        }

        return $this->db->connection()->transaction(function () use ($superAdmin, $businessName, $email): TenantInvitation {
            $invitation = TenantInvitation::query()->create([
                'business_name' => $businessName,
                'email' => $email,
                'invited_by' => $superAdmin->id,
            ]);

            $this->audit->record('tenant_invitation.created', Actor::user($superAdmin->id), 'tenant_invitation', $invitation->id, null, [
                'business_name' => $businessName,
                'email' => $email,
            ], RequestContext::fromRequest(request()));

            SendInvitation::dispatch(SendInvitation::OWNER, $invitation->id, app()->getLocale())->afterCommit();

            return $invitation;
        });
    }

    public function resend(User $superAdmin, TenantInvitation $invitation): void
    {
        $this->assertSuperAdmin($superAdmin);

        if (! $invitation->isOpen()) {
            throw new InvalidArgumentException((string) __('Only an invitation that is still open can be sent again.'));
        }

        $this->audit->record('tenant_invitation.resent', Actor::user($superAdmin->id), 'tenant_invitation', $invitation->id, null, null, RequestContext::fromRequest(request()));

        SendInvitation::dispatch(SendInvitation::OWNER, $invitation->id, app()->getLocale())->afterCommit();
    }

    public function revoke(User $superAdmin, TenantInvitation $invitation): void
    {
        $this->assertSuperAdmin($superAdmin);

        $this->db->connection()->transaction(function () use ($superAdmin, $invitation): void {
            $locked = TenantInvitation::query()->lockForUpdate()->findOrFail($invitation->id);

            if (! $locked->isOpen()) {
                throw new InvalidArgumentException((string) __('This invitation was already accepted or revoked.'));
            }

            $locked->revoked_at = now()->toImmutable();
            $locked->token_hash = null;
            $locked->save();

            $this->audit->record('tenant_invitation.revoked', Actor::user($superAdmin->id), 'tenant_invitation', $locked->id, null, null, RequestContext::fromRequest(request()));
        });
    }

    /**
     * Called by the SendInvitation job: a new token, a signed link, the email.
     */
    public function deliver(string $invitationId, string $locale): void
    {
        $sent = $this->db->connection()->transaction(function () use ($invitationId): ?array {
            $invitation = TenantInvitation::query()->with('inviter')->lockForUpdate()->find($invitationId);

            if ($invitation === null || ! $invitation->isOpen()) {
                return null;
            }

            $token = $invitation->issueToken(self::ttlHours());
            $invitation->save();

            return [$invitation, $token];
        });

        if ($sent === null) {
            return;
        }

        [$invitation, $token] = $sent;

        $url = URL::temporarySignedRoute('invitations.owner.show', $invitation->expires_at ?? now()->addHours(self::ttlHours()), [
            'invitation' => $invitation->id,
            'token' => $token,
        ]);

        Mail::to($invitation->email)->locale($locale)->send(new InvitationMail(
            $url,
            $invitation->business_name,
            $invitation->inviter->name ?? (string) config('app.name'),
            null,
            self::ttlHours(),
        ));
    }

    /**
     * The invitation the link points at, if the token is its current one.
     */
    public function find(string $invitationId, string $token): ?TenantInvitation
    {
        $invitation = Str::isUuid($invitationId) ? TenantInvitation::query()->find($invitationId) : null;

        return $invitation !== null && $invitation->matchesToken($token) ? $invitation : null;
    }

    /**
     * Creates the business with $user as its owner. Single use: the row is
     * locked, and the token is cleared in the same transaction.
     */
    public function accept(string $invitationId, string $token, User $user): Tenant
    {
        return $this->db->connection()->transaction(function () use ($invitationId, $token, $user): Tenant {
            $invitation = TenantInvitation::query()->lockForUpdate()->find($invitationId);

            if ($invitation === null || ! $invitation->matchesToken($token) || ! $invitation->isPending()) {
                throw new InvalidInvitation((string) __('This invitation is no longer valid. Ask for a new one.'));
            }

            if (! $invitation->isFor($user->email)) {
                throw new InvalidInvitation((string) __('This invitation is for a different email address.'));
            }

            $actor = Actor::user($user->id);
            $context = ['invitation_id' => $invitation->id, 'invited_by' => $invitation->invited_by];

            $tenant = $this->tenants->create($invitation->business_name, $actor, $context);
            $tenant->run(fn () => $this->memberships->establishOwner($user, $actor));

            $invitation->accepted_at = now()->toImmutable();
            $invitation->accepted_user_id = $user->id;
            $invitation->created_tenant_id = $tenant->id;
            $invitation->token_hash = null;
            $invitation->save();

            $this->audit->record('tenant_invitation.accepted', $actor, 'tenant_invitation', $invitation->id, null, [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
            ], RequestContext::fromRequest(request()));

            return $tenant;
        });
    }

    /**
     * How long an invitation link works: INVITATION_TTL_HOURS, a platform
     * security limit, deliberately not a business setting (ADR 0020
     * amendment). Checked at boot by assertSafeConfiguration().
     */
    public static function ttlHours(): int
    {
        return config()->integer('invitations.ttl_hours');
    }

    /**
     * Refuses to boot with a link lifetime outside MIN_TTL_HOURS to
     * MAX_TTL_HOURS (ADR 0020 amendment): a typo must not leave links
     * working for months, or expiring before anyone can open them.
     */
    public static function assertSafeConfiguration(): void
    {
        $hours = config('invitations.ttl_hours');

        if (! is_int($hours) || $hours < self::MIN_TTL_HOURS || $hours > self::MAX_TTL_HOURS) {
            throw new LogicException('INVITATION_TTL_HOURS must be a whole number of hours from '.self::MIN_TTL_HOURS.' to '.self::MAX_TTL_HOURS.' (ADR 0020).');
        }
    }

    private function assertSuperAdmin(User $user): void
    {
        if ($user->is_super_admin !== true || ! $user->isActive()) {
            throw new AuthorizationException('Only an active Super Admin can manage business invitations.');
        }
    }
}
