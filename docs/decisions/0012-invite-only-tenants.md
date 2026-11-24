# 0012. Invite-only tenant sign-up

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §3, §4; ADRs 0004, 0007, 0010

## Context

The starter kit has public registration switched on. Anyone who reached the site could create an account, and the staging site becomes public when the first deploy goes out (PR-03). The product still has to decide how a new shop (tenant) comes into the system. Nitin decided on 24 Nov 2026.

## Decision

1. **Invite-only.** A tenant is created in one of two ways:
   - by the **Super Admin**, directly in the platform panel; or
   - by an **Admin accepting a Super Admin invitation**. Accepting it creates the tenant with that user as its owner (ADR 0004).
2. **The invitation link** must be:
   - **signed**: a Laravel signed URL, so it can't be altered;
   - **expiring**: a platform setting, 72 hours by default;
   - **single-use**: a random token stored only as a hash and marked used when the invitation is accepted;
   - **bound to the invited email address**.

   A Super Admin can revoke or resend an invitation. Creating, sending, accepting and revoking are all recorded in the audit log.
3. **Self-sign-up** stays behind the platform setting `tenancy.self_signup_enabled`, **default false**. If it's enabled later, the flow must:
   - verify the applicant's **phone by one-time password (OTP)**, sent through the SMS gateway (architecture §11; needs DLT-registered templates);
   - validate the **GSTIN format**: 15 characters, a valid state code in the first two digits, the embedded PAN pattern, and the check character.
4. **Until then**, Fortify's registration feature is switched off. The kit's registration page, `CreateNewUser` action and test are removed, along with the "Register" and "Sign up" links. A test confirms that `/register` returns 404.
5. **Built in PR-06/07:** invitations, tenant creation, and the setting itself. The typed settings framework (PR-10) then takes over the setting.

## Consequences

- Nobody can create an account on the staging site before invitations exist. The first Super Admin account is created from the command line on the server, and that command is described in the deploy runbook.
- Self-sign-up depends on an SMS gateway, which isn't scheduled before Phase 7. Enabling the setting early must fail safely: no sign-up without a working OTP channel.
- Fortify's registration stays off for good. Self-sign-up, when it comes, is its own flow, because it creates a tenant and not just a user.
