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

## Amendment (2026-12-01): major updates held back

Dependabot proposes every new version. Two majors don't suit us yet, so `.github/dependabot.yml` ignores them, each with a trigger to revisit. Patch and minor updates still arrive, are rebased onto `main`, and are merged one at a time once CI is green, because every merge deploys.

| Package | Held at | Why | Revisit when |
| --- | --- | --- | --- |
| `@types/node` | major 24 | The type definitions must match the Node major we run (`.nvmrc` and CI use Node 24). Newer types would accept Node APIs the runtime doesn't have. | We move Node to a new major: bump `.nvmrc`, CI and `@types/node` together in one PR. |
| `typescript` | 5.x | TypeScript 7.0 (the native port) ships no compiler API; one is expected in 7.1. typescript-eslint, which our ESLint uses, supports TypeScript `>=4.8.4 <6.1.0`. Our `tsconfig` uses none of the options 7.0 removes, so the move should be small. | typescript-eslint's supported range (typescript-eslint.io/users/dependency-versions) includes 7.x. |

Closed on this basis: #20 (`@types/node` 24 → 26) and #5 (TypeScript 5.9 → 7.0).

## Amendment (2026-12-09): a DOM for the front-end tests

Vitest needs a browser-like DOM to render pages for Testing Library and axe-core. The PR that adds the first front-end tests (the masters UI fixes) adds, as development dependencies, pinned:

- `vitest` 4.1.12, `@testing-library/react` 16.3.3, `@testing-library/dom` 10.4.2 and `axe-core` 4.14.1, as decided in point 3;
- **`jsdom` 27.4.0**, which point 3 doesn't name. It is Vitest's standard DOM, maintained, and never shipped to users. Vitest 5 and the newest jsdom need Node 22 or later, so these stay on releases that run on Node 20 until local Node is upgraded (CI runs Node 24).

Approved by Nitin on 9 Dec 2026, after #65: jsdom 27.4.0, for tests only. It stays a development dependency and is never part of the built assets.

## Amendment (2026-12-19): Node 24 locally, so jsdom and Vitest can move on

Local Node moves to 24, the version CI uses, and `engines` in the root `package.json` becomes `>=24` (ADR 0010, amendment of the same date). That lifts the hold in the amendment of 9 Dec: Dependabot's #96 (`jsdom` 27 → 31, `vitest` 4 → 5) may be merged. Checked before merging: jsdom 31.3.0 carries SLSA provenance from `github.com/jsdom/jsdom` (tag `v31.3.0`, `.github/workflows/publish.yml`), `npm audit signatures` verifies every package, its `prepare` script doesn't run for registry installs, the root `.npmrc` sets `ignore-scripts=true`, and the 21 Vitest files pass on Node 24 without edits.

## Amendment (2026-12-23): bacon/bacon-qr-code as a direct dependency

Approved by Nitin on 23 Dec 2026 for the web counter's UPI QR (ADR 0035 §12): `bacon/bacon-qr-code`, already installed as a dependency of `laravel/fortify` (v3.1.1 in `composer.lock`), becomes a direct dependency, pinned, when W2a adds it. The server renders the QR as SVG. No PDF library is approved: A4 and A5 copies are printed by the browser (ADR 0035 §12). The Tauri counter's offline QR generator is chosen in C0, with the rest of its package list.
