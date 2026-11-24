# 0008. Laravel React starter kit; permissions built in-house

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-8, TDR-9; build-brief.md §5, §6

## Context

The brief requires asking before adding any package not named in the architecture or the brief. Named so far: Laravel 13, Inertia.js, React, TypeScript, Tailwind, shadcn/ui on Radix, Sanctum, stancl/tenancy v3, Pint, Larastan, Pest and ESLint. Login, TOTP two-factor authentication and the back-office UI shell still need a foundation.

## Decision

1. **Create `/server` from the official Laravel 13 React starter kit.** It provides Inertia, React, TypeScript, Tailwind and shadcn/ui, plus two first-party packages:
   - `laravel/fortify`: login, password reset, TOTP two-factor authentication, recovery codes and login rate limiting. Its own dependencies for TOTP and QR codes come with it.
   - `laravel/wayfinder`: typed TypeScript helpers for Laravel routes.
2. **Build roles and permissions in-house** instead of using spatie/laravel-permission. The rules in ADR 0004 (levels, grant-only-what-you-hold, limit values per role, scope per membership) would be custom code on top of spatie anyway.
3. **Front-end test and accessibility tooling (development only):** Vitest, Testing Library, `eslint-plugin-jsx-a11y` and `axe-core`.
4. **Everything else** still needs approval before it's added. Exact versions are pinned when installed.

## Consequences

- Once generated, the starter kit is our code; upstream changes aren't pulled in automatically. It's reorganised into the domain modules, and its UI components move to `/packages/ui` in PR-08.
- Fortify's features are configured to the brief's rules: 12-character minimum, breached-password check, TOTP required by role, and lockout.
- The permission system is ours to test thoroughly. It's covered in PR-07.
