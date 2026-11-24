# 0007. Global identity with tenant memberships on one domain

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-3, §7, §9; build-brief.md §3, §6; ADRs 0004, 0006

## Context

Tenant isolation uses PostgreSQL row security keyed on `app.tenant_id` (TDR-3, brief §6). Logging in, and looking up an API token, happen **before** the tenant is known. Tables read at that point can't be filtered by tenant. Some users, for example a chartered accountant serving several shops, need access to more than one tenant.

Identifying the tenant by subdomain would need wildcard DNS and wildcard TLS certificates on cPanel, which aren't verified.

## Decision

1. **One domain**, `pos.adaptiveenterprisesolutions.com`. No tenant subdomains.
2. **Global identity.** `users` is a platform table. A user's email is unique across the platform, compared case-insensitively. Cashiers may have no email; they are identified within a tenant by a staff code and PIN on a registered device.
3. **Memberships.** `tenant_user` links a user to a tenant. Roles, scopes and limits are held per membership, so a user can be Accountant in one tenant and Admin in another.
4. **Choosing the tenant.** After login, a user with several memberships chooses a tenant. The choice is kept in the session. Switching tenants regenerates the session and re-checks the membership.
5. **Tenant identification:**

   | Channel | Tenant comes from |
   | --- | --- |
   | Back office (web) | The chosen membership in the session |
   | Counter, PWA, DMS connector | The device or connector token, which belongs to exactly one tenant |
   | Queued jobs | The tenant ID serialised with the job |

6. **No tenant row security on platform tables:** `users`, `personal_access_tokens`, `sessions`, `password_reset_tokens`, and the platform side of `tenant_user`. Only the Identity module reads them, and every read is filtered by the authenticated user or token.
7. **stancl/tenancy v3** provides the tenant model, the `BelongsToTenant` scope and its bootstrappers. Our middleware initialises tenancy from the sources above instead of from the domain.
8. **Super Admin** users have no tenant membership. Support access (ADR 0004) creates a temporary, audited one.

## Consequences

- Platform tables are the part of the schema that row security doesn't protect. Tests cover the Identity module's queries directly: one user can't list another user's memberships or tokens.
- A user removed from every tenant can still log in, but sees no tenant until invited again.
- Moving to subdomains later would only change how the tenant is identified. The data model stays the same.
