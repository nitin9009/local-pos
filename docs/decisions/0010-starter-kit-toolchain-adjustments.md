# 0010. Starter kit toolchain adjustments

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §6, §9; ADRs 0006, 0008, 0009

## Context

ADR 0008 chose the official Laravel React starter kit. Its `main` branch (commit `012f4248f70e`, 10 Nov 2026) brings more than Inertia, React, TypeScript, Tailwind, shadcn/ui, Fortify and Wayfinder:

| Item | What it is |
| --- | --- |
| `laravel/chisel` (in `require`) | A setup-time tool that removes unwanted starter-kit features |
| `laravel/pao` (dev) | Reformats test output for AI agents |
| `laravel/sail` (dev) | Docker development environment |
| `@laravel/multiplex` (optional) | Process runner for `php artisan dev` |
| Vite+ (`vite-plus`, `vp`) | VoidZero's toolchain. `vite` is aliased to `@voidzero-dev/vite-plus-core`, and its own linter and formatter replace ESLint |
| React Compiler | Through `@rolldown/plugin-babel` and `babel-plugin-react-compiler` |
| Passkeys | An optional login feature |
| Test setup | PHPUnit (not Pest), `RefreshDatabase`, SQLite, Larastan level 7 |

The brief names Vite, ESLint, Pest and Larastan level 8, and says to ask before adding any other package. Also, the `postgres:10.23` Docker tag that brief §8 and ADR 0009 assume is no longer published.

## Decision

1. **Login features kept:** email verification, registration, TOTP two-factor and password confirmation. **Passkeys removed**: the brief requires TOTP, and passkeys would add `@laravel/passkeys`. Registration stays for now. Whether public sign-up creates a tenant is decided in PR-06 or PR-07; it can be switched off in `config/fortify.php`.
2. **Removed:** `laravel/chisel`, `laravel/pao`, `laravel/sail`, `@laravel/multiplex`, Vite+, and the React Compiler with its two Babel packages. `concurrently` stays as a development dependency, because `php artisan dev` falls back to it.
3. **Plain Vite 8.3 and ESLint 10**, with `typescript-eslint` (strict), `eslint-plugin-react-hooks` and `eslint-plugin-jsx-a11y`.
   - `eslint-plugin-jsx-a11y` 6.10.2 declares support for ESLint 9 at most. A root `overrides` entry accepts ESLint 10. The plugin uses none of the APIs ESLint 10 removed, and it runs cleanly against the code.
   - ESLint 9 was rejected because npm marks it unsupported.
   - Revisit when the plugin declares ESLint 10 support.
4. **Accessibility fixes in the kit:**
   - Positive `tabIndex` values removed from the login and registration forms, so focus follows the page order.
   - `jsx-a11y/no-autofocus` switched off, with the reason in `eslint.config.js`: focusing the first field of a single-purpose form is deliberate (brief §5).
5. **Pest 4** runs the kit's class-based tests unchanged. New tests are written in Pest style. Every database test uses `DatabaseTransactions`, because the runtime role can't run `migrate:fresh` (ADR 0006).
6. **Larastan level 8.** The kit's controllers now receive the user through `#[CurrentUser]` instead of assuming `$request->user()` isn't null.
7. **Composer `config.platform.php` is `8.4.1`.** Symfony 8.1 needs at least 8.4.1. Host check H3 confirms the server's patch level.
8. **Node 24** (LTS) in CI, set in `.nvmrc`. `engines` allows 20.19 or later for local work.
9. **CI uses `postgres:10.23-bullseye`.** It's the same PostgreSQL release, on Debian, with the `en_US.utf8` locale the host's database uses.
10. **npm workspaces** at the repository root (`server`, `packages/*`), with one lock file. `ignore-scripts=true` moves from the kit to the root `.npmrc`.

## Consequences

- Removing Vite+ also removed its formatter. Prettier replaces it (ADR 0011).
- Registration was later switched off and removed (ADR 0012).
- Removing Vite+ means following upstream starter-kit changes by hand. The kit is our code from here on anyway (ADR 0008).
- Dropping the React Compiler gives up automatic memoisation. It can be added back later as an optimisation if profiling shows a need.

## Amendment (2026-12-19): Node 24 locally too

Point 8 allowed Node 20.19 or later for local work. From now on `engines` is `>=24`, matching `.nvmrc` and CI: Vitest 5 and jsdom 31 need Node 22 or later (undici 8, which jsdom uses, 22.19 or later), and one version everywhere is simpler. `.npmrc` has no `engine-strict`, so an older Node gets a warning from npm, and the front-end tests then fail to start. The local development runbook explains installing Node 24.
