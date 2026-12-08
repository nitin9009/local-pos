# 0018. Roles, permissions and the user lifecycle

- Status: Accepted (2026-11-26; amended below)
- Date: 2026-11-26
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §3 and §6; architecture.md ADM-01 and §9; ADRs 0004, 0006, 0007, 0012, 0014, 0015, 0016, 0017

## Context

ADR 0004 sets the role hierarchy: Super Admin, Admin, Manager, Accountant, Inventory staff and Cashier, at four levels. Its rules are that users manage only lower levels, grant only permissions they hold, and that limits belong to the role. Brief §3 adds three requirements:
- the catalogue is defined in code and seeded, never typed into the database;
- Admins can build custom roles scoped to a company or a branch;
- every route, endpoint, page and job is authorised.

The starter kit lets users delete their own account. Deleting a user would break the audit trail (ADR 0015) and every foreign key to them. The platform must also never lose its last active Super Admin.

The approach in PR-07 needs settling on five points:
- Where do permissions live?
- How does scope (company, branch) combine with permissions?
- How are the hierarchy rules enforced?
- How is two-factor sign-in required per role?
- What replaces deletion?

## Decision

1. **Catalogue in code.** `config/permissions.php` is the only source of permission keys, role limits and the system roles' defaults.
   - `php artisan permissions:sync` upserts the catalogue into the platform table `permissions`. It then installs any missing system role in every tenant, and gives the Admin role any tenant permission it lacks.
   - It runs on every deploy after the privilege check (before activation) and in CI.
   - A key removed from the file is retired (`retired_at`), never deleted. Only keys in the file are honoured, so a retired grant stops working at once.
   - Platform keys (`platform.*`) can never be given to a tenant role.
2. **Tenant tables, made with `TenantSchema`:**
   - `roles`: level 2–4; scope type tenant, company, branch or counter; `requires_two_factor`; `limits` jsonb; `archived_at`;
   - `role_permissions`;
   - `memberships`: one per user per tenant, with status and the owner flag; at most one owner per tenant (partial unique index);
   - `membership_roles`: a role assignment, with an optional company or branch.
   - All carry the standard RESTRICTIVE tenant policy, unchanged. A user's list of tenants, needed by the tenant picker, is built in PR-08 without widening any policy (CLAUDE.md: new policies may only narrow access).
3. **System roles** are installed when a tenant is created (`TenantService::create`), in the same transaction and audit chain:

   | Role | Level | Scope | Two-factor |
   | --- | --- | --- | --- |
   | Admin | 2 | tenant | Yes |
   | Manager | 3 | branch | No |
   | Accountant | 3 | company | Yes |
   | Inventory staff | 3 | branch | No |
   | Cashier | 4 | counter | No |

   - The Admin role always holds every tenant permission and the most generous limits; nobody can edit it.
   - An Admin may change the permissions and limits of the other system roles. Their name, level, scope and two-factor rule are fixed.
   - Cashier assignments need counters, so they start with device registration (PR-09).
4. **Custom roles** have level 3 or 4 and apply to a company or a branch (ADR 0004 §3). They are archived, never deleted.
5. **Scope.** A permission is held through an assignment:
   - a tenant-wide assignment applies everywhere;
   - a company assignment applies to that company and its branches;
   - a branch assignment applies to that branch only.

   `Gate::before` answers every catalogue key: platform keys by active Super Admin status, and tenant keys by `TenantAccess` for the model passed (a Company, a Branch, or any model with `company_id` / `branch_id`). A false answer is final. Abilities outside the catalogue fall through to policies. A check with no model means "anywhere". That is enough to show a page, but queries behind it must still be limited to the scopes the user holds.
6. **Limits** are integers or booleans: discount in basis points, edit window in minutes, return limit in paise, cost and margin visibility. With several roles in a scope, the most generous value wins. Report access is a set of permissions (`reports.*`).
7. **Hierarchy** (`App\Authorization\Hierarchy`), enforced by `MembershipService` and `RoleService`, which are the only paths that change memberships and roles:
   - you manage only members and roles at a level below yours;
   - the tenant owner also manages other Admins;
   - nobody in the tenant manages the owner or themselves;
   - you need `users.manage` wherever the member's roles, and the role you assign, apply;
   - a member with no roles can be deactivated only with tenant-wide `users.manage`;
   - you grant only permissions you hold over the scope you grant, and limits no more generous than yours;
   - shaping a role needs `roles.manage` and the permissions, tenant-wide.

   Each refusal is an `AuthorizationException` (HTTP 403) with the reason. Every change goes into the tenant's audit chain in the same transaction.
8. **Owner.** The first Admin becomes the owner (`MembershipService::establishOwner`, called by the invitation flow of ADR 0012 in PR-07b). The owner can't be deactivated or lose the Admin role. Only an active Super Admin can move ownership to another active Admin, with a reason, audited as a `support` actor.
9. **Two-factor sign-in** is required for Super Admins always, and inside a tenant when any role the user holds there requires it. It is per tenant, because one person can be an Admin in one business and a Cashier in another (ADR 0007).
10. **Users are deactivated, never deleted.**
    - `users.deactivated_at` is added; the runtime user loses DELETE (and TRUNCATE) on `users`, `memberships`, `roles` and `permissions`, pinned in `PrivilegeGuard`.
    - The settings delete route, its controller method, request class and UI are removed.
    - `User::delete()` throws.
    - A deactivated user can't sign in and gets the same error as a wrong password, inside the guard's timebox. Their session rows are deleted at once, and `EnsureUserIsActive` ends any other session at its next request.
11. **Last active Super Admin.** `App\Platform\Users\UserAdministration` deactivates, reactivates, grants and revokes Super Admin for active Super Admins only, with a reason in the platform audit chain. It locks every active Super Admin row before checking, so the last one can't be deactivated or demoted, even by two concurrent requests.
12. **Every route is authorised.** `App\Http\RouteAccess` lists the public routes (sign-in, password reset, two-factor challenge, welcome, health) and the self-service routes (the user's own account). Every other route needs `can:` middleware, and `RouteAuthorizationTest` names any route that has neither. The private disk's `/storage/{path}` routes are switched off, because nothing used them.

## Consequences

- Adding a permission is a code change plus a deploy. The Admin role gains it automatically; other roles don't until an Admin grants it.
- Pages that list rows must filter to the scopes the user holds; a gate check with no model is not enough. PR-08 and later add policies per model on top of `TenantAccess`.
- `TenantAccess` is scoped (one per request or job) and memoises one membership per tenant and user, loaded in 5 queries. Services that change roles call `forget()`.
- Tenants created before this release get their system roles from the first `permissions:sync` on deploy. Their owner is set when a Super Admin or the invitation flow establishes one.
- A Super Admin has no tenant permissions by status. Reading tenant data waits for support access (PR-09).
- `RuntimePrivilegesTest` now pins four more tables without DELETE.
- Revisit counter-scoped assignments in PR-09, and the tenant picker (cross-tenant membership list) in PR-08.

## Amendment (2026-11-26, on acceptance)

Nitin confirmed the decisions above after PR #15, with these additions:

1. **Tenant picker.** The `memberships` policy is not widened. A SECURITY DEFINER function owned by the schema owner, with `search_path` pinned to `pg_catalog` and EXECUTE for the runtime user only, returns the caller's own active memberships; the application passes the signed-in user's ID. FORCE row-level security binds the owner too, so the function reads a platform directory kept by a trigger instead of `memberships` itself (ADR 0019).
2. **Admin role** stays immutable with every permission, and the roles page shows it as "System, not editable".
3. **Super Admins** have no tenant access by status. Support access (PR-09) must be time-limited, written to the tenant's audit chain, and visible to the tenant owner.
4. **Cashier assignments** start with counters in PR-09.
5. **`/storage` routes** stay off. Files will be served only through signed, permission-checked routes.

## Amendment (2026-12-01): People page, role editor, translated refusals (PR-07c)

1. **People** (People and access → People) lists everyone in the business, with their roles and where each applies.
   - Listing needs `users.view`. Changes need `users.manage`: give a role at the right company or branch, remove a role, and remove or restore access with a reason.
   - Each person shows controls only where `Hierarchy` says you may manage them, and the server checks again on every change, through `MembershipService`.
   - About a dozen queries, however many people the business has.
2. **The role editor** (`roles.manage`):
   - Create a custom role (level 3 or 4, for a company or a branch), change a role's permissions and limits, and archive a custom role with a reason.
   - Permissions you don't hold for the whole business are shown but can't be ticked; limits show your own as the ceiling. The server checks both again.
   - The Admin role can't be edited.
   - People type limits in % and ₹; the page converts them to basis points and paise with string and integer arithmetic only, and the server accepts only whole numbers.
3. **Refusals are translated.** Every `Hierarchy` refusal, and every service message a user can see, is a `__()` sentence with placeholders. It names a permission by its translated description, a role by its name, and limits by their labels (new `label` keys in `config/permissions.php`). The role editor's group headings come from the new `permissions.groups`, and `PermissionCatalogue::problems()` requires one for every permission group. The Invitations page now shows the real reason instead of a generic message.

## Amendment (2026-12-08): roles no longer require two-factor sign-in

ADR 0027 removes the per-role two-factor rule (decision 9 and the roles table's Two-factor column). The role editor no longer offers it. The `roles.requires_two_factor` column is no longer read and will be dropped by a later contract migration.
