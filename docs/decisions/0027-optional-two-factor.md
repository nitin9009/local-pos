# 0027. Two-factor sign-in is each user's choice, except for Super Admins

- Status: Accepted
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §6; architecture.md §9 (Authentication row); ADRs 0004 (decision 7), 0017 (decision 5), 0018 (decision 9), 0024 (step-up)
- Replaces: on this point only, brief §6 ("TOTP two-factor authentication required for Super Admin, Admin and Accountant") and the decisions above

## Context

The brief required TOTP for Super Admin, Admin and Accountant. ADRs 0004, 0017 and 0018 carried this out per role. Each role had a `requires_two_factor` flag: on for Admin and Accountant, and settable on custom roles. `RequireTwoFactor` kept anyone holding such a role on the Security page until two-factor was set up.

After using it, Nitin decided (2026-12-08) that two-factor sign-in should be up to each user. The prompt came from a real lock-out. The Security page offered **Disable 2FA** to people who were required to keep it. Turning it off then confined them to that page until they set it up again.

Super Admins are a different case:
- they reach every business on the platform;
- support access needs a current TOTP code to enter a business or ask for write access (ADR 0024 §2). Without two-factor, support access couldn't work.

## Decision

1. **Super Admins must use two-factor sign-in.**
   - They can't use the back office until it is set up and confirmed.
   - They can't turn it off. The Security page doesn't offer it, and `RequireTwoFactor` refuses Fortify's disable route for them, with 403 for JSON and a form error otherwise.
   - `User::mustUseTwoFactor()` is true for Super Admins only.
2. **Everyone else chooses.** This covers Admins, Accountants, other roles and business owners. Each may turn two-factor sign-in on or off on their Security page, which needs a recent password confirmation (Fortify). When it is on, it is asked for at every sign-in, as before.
3. **Roles no longer require it.**
   - The role editor's "Two-factor sign-in" option and the roles list's badge are removed.
   - `RoleService` and `SystemRoles` no longer set the flag, and the permission catalogue no longer declares it.
   - `TenantAccess::requiresTwoFactor()` is removed.
4. **Expand/contract.** The `roles.requires_two_factor` column stays for now and is no longer read or written. Existing Admin and Accountant roles keep `true` there, which changes nothing. A later contract migration drops it, once no deployed release reads it.

## Consequences

- **Sign-in to a business is a password only, unless the user turns two-factor on.** Accounts at the business level are therefore more exposed to stolen or guessed passwords. These still apply:
  - breached-password checks;
  - 12-character minimum;
  - per-email and per-IP lockouts;
  - idle and absolute session limits;
  - audit of every sign-in.
- **ASVS 4.3.1** (administrative interfaces use multi-factor) is met for the platform administration, since Super Admins must use it. For a business's own Admins, it is the owner's choice: the mapping records it as a deliberate deviation.
- **Revisit when customer data arrives** (production in India, ADR 0001), or if a business asks to require it of its own staff. That would be a business setting (ADR 0025), off by default, checked by `RequireTwoFactor`.

## Amendment (2026-12-08): a business may require it of Admins and Accountants

Nitin asked for this after #55: two-factor stays optional by default, and each business can choose to require it.

1. **Business setting `security.require_two_factor`** ("Require two-factor sign-in for Admins and Accountants"), off by default.
   - It is set for the whole business only, needs `settings.manage` held for the whole business, and is audited like every setting (ADR 0025).
   - When it is on, anyone holding the business's Admin or Accountant role is sent to set up two-factor before using the back office, and can't turn it off. The rule lives in `App\Authorization\TwoFactorRule`, behind `User::mustUseTwoFactor()` and `RequireTwoFactor`.
   - Other roles still choose. Custom roles are not covered; a business that wants them covered can ask, and the role list goes in `TwoFactorRule::ROLES`.
2. **It never shuts out the owner.** An owner without confirmed two-factor is not sent to set it up, so the owner who turns the setting on (or any owner) keeps access. Once the owner's two-factor is confirmed, the setting binds them like any Admin: they can't turn it off while it is on. It applies to every owner, not only the one who turned it on, because the setting stores no "who"; a business has one owner (`memberships_tenant_id_owner_unique`).
3. **A suggestion banner** for owners and Admins without two-factor, on every back-office page except the Security page.
   - "Not now" hides it for 30 days (`users.two_factor_prompt_dismissed_at`, expand-only), through the self-service route `two-factor-prompt.dismiss`.
   - It is not shown in support mode.
4. **The Super Admin's Tenants page shows whether each owner uses two-factor sign-in.**
   - Ownership lives in the business's own `memberships` table, which the platform page never reads. So the tenant's `data` keeps a copy of the owner's user ID (`owner_user_id`), written only by `TenantService::recordOwner()` and audited as `tenant.owner_recorded` in the platform chain.
   - `MembershipService` updates the copy when ownership is set up or transferred, and `permissions:sync` fills it for businesses that predate this.
   - The page reads only `users.two_factor_confirmed_at` for those IDs, never the secret.
   - The copy is for display only and is never used to authorise anything.

**Consequences.**
- ASVS 4.3.1 for a business's Admins becomes the business's choice, with a control it can turn on. The default deviation recorded above still applies.
- There is no migration on `tenants`: `data` is already changed only through `platform_update_tenant()`.
