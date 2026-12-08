# 0004. Role hierarchy: six roles in four levels

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md ADM-01, §9; build-brief.md §3

## Context

Architecture ADM-01 defines four roles: owner, manager, accountant and cashier. §9 requires password plus TOTP for "owners and accountants". The brief replaces these with a strict six-role hierarchy and adds platform-level Super Admin access.

## Decision

1. Roles and levels:

   | Level | Role | Scope |
   | --- | --- | --- |
   | 1 | Super Admin | Platform |
   | 2 | Admin | Tenant |
   | 3 | Manager | Branch or branches |
   | 3 | Accountant | Company |
   | 3 | Inventory staff | Branch or branches |
   | 4 | Cashier | Assigned counter |

2. **Hierarchy rules**, enforced on the server for every action:
   - a user manages only users and roles at a level **below** their own;
   - a user grants only permissions they hold themselves;
   - limits (maximum discount %, bill edit window, return limit, cost and margin visibility, report access) belong to the role, not the code.
3. **Custom roles.** An Admin can create custom roles from the permission catalogue, scope them to a company or a branch, and give them level 3 or 4. The catalogue is defined in code and seeded from config. It is never typed into the database by hand.
4. **Tenant owner.** The architecture's "owner" is an Admin with an `owner` flag. The first Admin of a tenant holds it. Only the owner can manage other Admins, because Admins can't manage their own level. Super Admin can transfer the flag through a logged support action.
5. **Managers and users.** By default, Managers don't manage users. An Admin can grant `users.manage` scoped to a branch, which still allows managing only levels below 3.
6. **End user** means the counter cashier. Customers are not system users in the early phases.
7. **TOTP** is required for Super Admin, Admin and Accountant. Cashiers sign in with a PIN, only on a registered device.
8. **Super Admin** reads tenant data only through support access: time-limited, with a reason, recorded in the audit log and visible to the tenant's Admin.

## Consequences

- Architecture ADM-01 is superseded for the list of roles. Its intent (limits on discounts, edits and cost visibility) is kept.
- Authorisation tests cover a matrix of every role against every level and permission, including attempts to escalate.
- Customer-facing logins (for example a loyalty portal) would need a new decision.

## Amendment (2026-12-08): two-factor sign-in is optional below Super Admin

ADR 0027 replaces the two-factor rule in decision 7. Only Super Admins must use two-factor sign-in. Admins, Accountants and everyone else choose for themselves.
