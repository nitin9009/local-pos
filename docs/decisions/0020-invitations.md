# 0020. Invitations: owners of new businesses and members of existing ones

- Status: Accepted, with the link-lifetime amendment
- Date: 2026-12-08 (proposed 2026-12-01)
- Deciders: Nitin (product owner)
- Relates to: ADRs 0004, 0007, 0012, 0014, 0015, 0017, 0018, 0019

## Context

ADR 0012 makes tenants invite-only. A Super Admin invites the owner of a new business, and the link must be signed, expiring, single-use and bound to the invited email. Businesses also need to bring in their own staff, within the role hierarchy (ADR 0004, 0018).

On 1 December 2026 Nitin chose two things:
- split the work into PR-07b (invitations) and PR-07c (the Users page and role editor);
- create the business when the owner invitation is **accepted**, not when it's sent.

## Decision

1. **Two kinds, two tables.**
   - `tenant_invitations` is a platform table: no business exists yet. Its reference to the business that acceptance created is `created_tenant_id`, not `tenant_id`, because this is not a tenant table (`TenantTablesTest`).
   - `member_invitations` is a tenant table under row-level security. One business never sees another's invitations, even through a mistaken query.
   - Both are kept for the record: the runtime user has no DELETE on either (`PrivilegeGuard`).
2. **Tokens are never stored in plaintext.**
   - The `SendInvitation` job carries only the invitation's ID. It issues a fresh 48-character token, stores its SHA-256 hash and the expiry, and builds a `URL::temporarySignedRoute` link that goes straight into the email. The token never reaches the `jobs` table or the audit log.
   - Resending rotates the token, so the earlier link stops working at once.
   - The link expires after `INVITATION_TTL_HOURS` (72 by default). This stays a platform security limit in `.env`; see the amendment.
3. **Acceptance** (`AcceptInvitationController`, routes behind `signed`):
   - the token must be the invitation's current one, and the invitation pending: not accepted, revoked or expired;
   - the signed-in user, or the new account, must have the invited email address;
   - the invitation row is locked `FOR UPDATE`, and the token is cleared in the same transaction, so a link works once;
   - someone new sets their name and a password (`Password::defaults()`). The link proves the address, so the email counts as verified. If acceptance fails, the new account is rolled back with it;
   - someone with an account signs in first; Fortify brings them back to the link (`url.intended`);
   - someone signed in as another address is refused;
   - acceptance regenerates the session ID and opens the business (ADR 0019).
4. **Owner invitations.** Only an active Super Admin invites, resends or revokes them (`can:platform.tenants.manage`, and checked again in `OwnerInvitations`). Acceptance runs in one audited transaction:
   - `TenantService::create`, which installs the system roles;
   - `MembershipService::establishOwner`, which makes the invitee the owner with the Admin role.

   The new owner must then set up two-factor sign-in (ADR 0018).
5. **Member invitations** are checked exactly like assigning the role (`Hierarchy::assertCanAssign`):
   - `users.manage` where the role applies;
   - a role below the inviter's level (the owner may also invite Admins);
   - only permissions and limits the inviter holds.

   The check runs at sending, and again at acceptance against the inviter's current access. A deactivated inviter's invitations stop working. Acceptance uses `MembershipService::joinByInvitation`, which audits the new membership and role with the invitee as actor, and the invitation and inviter in context. A link names its business, and acceptance runs inside that business's tenant context. Changing the business in the link breaks its signature.
6. **Audit.**
   - Owner invitations: `tenant_invitation.created`, `.resent`, `.revoked` and `.accepted` in the platform chain.
   - Member invitations: `member_invitation.*` and the membership entries in the business's chain.
7. **Pages.**
   - Platform → **Tenants**: businesses, owner invitations, and inviting a new business.
   - People and access → **Invitations**: invite with a role and a company or branch; send again; revoke.
   - The acceptance page uses the sign-in layout.
   - All of them are translated (ADR 0019).
8. **Email.** One `InvitationMail` (Markdown) in the inviter's language. In production it goes through the cPanel mailbox (`MAIL_*` in the shared `.env`), sent by the queue worker that cron starts every minute.

## Consequences

- The platform can create businesses without a database console. Until PR-07c adds the Users page, a business's people can be invited but not yet listed or managed in the UI.
- Hierarchy's refusals aren't translated yet. The Invitations page shows one translated message instead; PR-07c translates the reasons.
- Invitations take up to a minute to arrive on the host, because the worker runs from cron (ADR 0003).
- A Super Admin sees a business's name and status on the Tenants page, never its data (ADR 0018).

## Amendment (2026-12-08): the link lifetime stays a platform security limit

§2 said the settings framework would take over `INVITATION_TTL_HOURS` in PR-10. On 8 December 2026 Nitin decided it won't.

- **Deliberately not a business setting.** How long an access-granting link works is a security limit for the whole platform, like the session timeouts (ADR 0017). A business must not be able to lengthen it. ADR 0025 settings are for what a business may reasonably change, so this stays in `.env`, read through `config/invitations.php`.
- **Allowed range: 1 to 168 hours** (1 hour to 7 days), 72 by default. `OwnerInvitations::assertSafeConfiguration()` runs at boot, beside `SupportPermissions::assertSafeConfiguration()`. It refuses to start with a value outside the range, or with one that isn't a whole number (which reads as 0). A typo can't leave links working for months, or expiring before anyone opens them. A deploy with a bad value fails its health check and rolls back.
- Owner and member invitations use the same limit.
