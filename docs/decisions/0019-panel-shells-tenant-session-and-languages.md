# 0019. Panel shells, the tenant session and languages

- Status: Accepted
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §3–§6; architecture.md NFR on Hindi and English; ADRs 0002, 0004, 0007, 0012, 0014, 0017, 0018

## Context

PR-08 turns the starter kit into the product's back office. It needs:
- an Admin shell inside a tenant and a Super Admin shell outside one;
- navigation that shows only what the user may do;
- Hindi and English per user;
- light and dark themes that meet WCAG 2.1 AA, with full keyboard use;
- a Ctrl+K command palette and empty states.

Identity is global and a user can belong to several tenants (ADR 0007), so the session must say which tenant is open, and the user must be able to list theirs.

Listing a user's tenants crosses tenants. `memberships` has a RESTRICTIVE tenant-only policy with FORCE (ADR 0014), and CLAUDE.md allows new policies only to narrow access. FORCE also binds the table owner, so a SECURITY DEFINER function can't read memberships across tenants either.

## Decision

1. **Tenant directory.** `user_tenant_directory` is a platform table holding (user_id, tenant_id, status) and nothing else.
   - The runtime user has **no** rights on it (pinned as `[]` in `PrivilegeGuard`).
   - A SECURITY DEFINER trigger on `memberships` (`EXECUTE PROCEDURE`, for PostgreSQL 10) keeps it in step. Memberships are never deleted, so inserts and status updates are enough.
   - `public.platform_user_tenants(user_id)` returns that user's active memberships in active tenants. It is SECURITY DEFINER, with `search_path = pg_catalog`, and only the runtime user may execute it.
   - `App\Tenancy\UserTenants` calls it only for the user signed in on the web guard.
   - The backfill lifts FORCE for one statement inside the migration's transaction (ADR 0014 §10).
   - `TenantTablesTest` names this table as the one platform table allowed to carry `tenant_id`.
2. **Tenant session.** The chosen tenant's ID is stored in the session.
   - `InitializeTenantFromSession` re-checks it on every request, with the tenant context set: the tenant must be active, and the user must hold an active membership.
   - If either check fails, the choice is dropped and the request runs with no tenant, which sees no tenant rows.
   - A user with exactly one tenant gets it chosen at sign-in.
   - Switching tenant regenerates the session ID (ASVS 3.2.1).
   - Tenant pages use route middleware `tenant`, which redirects to the picker. It runs before `can:` (middleware priority), so a missing tenant gives the picker, not a 403.
   - The middleware runs before `RequireTwoFactor`, so a tenant role can require two-factor sign-in (ADR 0018).
3. **Shells and navigation.**
   - `App\Http\Navigation` builds the sidebar on the server, filtered with the same gates as the routes, and translated.
   - Inside a tenant it shows the Admin shell, with the business name and **Switch business**. A Super Admin outside any tenant gets the platform shell.
   - Hiding an entry is only a convenience: every route still needs `can:` (`RouteAuthorizationTest`).
   - The shared `auth.user` prop carries only the fields the shell needs, never the model.
4. **Languages.**
   - `users.locale` is `en` or `hi`, defaulting to `en`. A guest's choice is kept in the session. The browser's language is not used, because a shared shop computer would change language between staff.
   - Keys are the English text, as in Laravel's JSON translations. `lang/hi.json` holds the Hindi, and `lang/hi/*.php` holds the framework's sign-in, password and validation messages; any missing key falls back to English.
   - The server shares the current language's JSON as a page prop. English shares nothing, because its keys are the text.
   - The front end translates with `t()`. Strings defined outside components are marked with `tk()`.
   - `TranslationsTest` fails on any key without its Hindi, on leftover Hindi, and on changed placeholders.
   - `<html lang>` follows the language. Fonts fall back to Noto Sans Devanagari or Nirmala UI.
   - No i18n package.
5. **Tokens and accessibility.**
   - The design tokens move to `packages/ui/src/tokens.css`, shared with the counter and the PWA later.
   - `DesignTokensContrastTest` checks AA in both themes: 4.5:1 for text, and 3:1 for focus rings (at the 50% opacity they're drawn with) and for form-field borders (1.4.11).
   - The kit's values failed four of these checks. They are corrected:
     - dark sidebar primary text was 1:1;
     - light muted text on muted backgrounds was 4.3:1;
     - focus rings were 1.2:1;
     - input borders were 1.3:1.
   - Every app page has a skip link, labelled controls, and status messages in `role="status"`. The password-visibility toggle is reachable by keyboard.
6. **Command palette** (Ctrl+K or ⌘K): a combobox with a listbox (WAI-ARIA `aria-activedescendant` pattern) over the permission-filtered navigation, plus switching business, settings, theme and language. Built on the existing Dialog, with no new package.
7. **Empty states** come from a shared `EmptyState` component in `packages/ui`.
8. **Roles page.** A read-only list of roles, behind `tenant` and `can:roles.view`, in two queries. The Admin role is labelled "System, not editable". Editing, the users list and invitations come in PR-07b.
9. **Starter-kit leftovers removed:** the header layout, the card and split sign-in layouts, the nav footer and the navigation-menu component. The welcome page becomes a short product page with no sign-up (ADR 0012).

## Consequences

- Every new string needs its Hindi in the same PR, and CI enforces it. The Hindi was written by the developer and should be reviewed by a native speaker before customers see it.
- A tenant page is three steps: `tenant` middleware, a `can:` permission, and its query limited to the user's scopes.
- Each signed-in request with a tenant costs about 8 short queries: the tenant, the membership with its roles (5), and the context settings. These run in the same US East round trips as before; caching them is a later optimisation, keyed by tenant (ADR 0014).
- `user_tenant_directory` is denormalised. If the trigger were ever dropped, the picker would go stale but access would not widen: every request re-checks the membership under row-level security.
- The `@radix-ui/react-navigation-menu` package is no longer used. It stays in `package.json` until a dependency clean-up, to avoid lock-file churn in this PR.

## Amendment (2026-12-01): labels, `<html lang>` and a glossary

- **Labels.** Text a screen reader or tooltip reads is interface text too. `aria-label`, `title`, `placeholder`, `alt`, `sr-only` text and dialog or sheet titles go through `t()`. `TranslationsTest` scans the front end and names any literal it finds; only `email@example.com` is allowed. The toaster moved from the app root into the layouts, because only inside the app can it read the language for its label.
- **`<html lang>`** is updated on Inertia's `success` event, which follows the POST and redirect of a language switch, as well as on `navigate` (back and forward).
- **Glossary.** `docs/i18n/glossary.md` sets the Hindi vocabulary. It prefers the words shopkeepers and accountants use (सप्लायर, प्राइस लिस्ट, एडजस्ट, ट्रांसफ़र, अकाउंटेंट, लेजर, टू-फ़ैक्टर साइन-इन) over formal Sanskritised ones, and व्यवसाय over टेनेंट. A native speaker reviews `hi.json` against it.

## Amendment (2026-12-01): icon-only controls

lucide-react 1.x renders icons `aria-hidden` unless they're given an accessible name, so an icon on its own names nothing.
- `local/no-icon-only-control` is a small ESLint rule in `server/eslint.config.js`, with no new package. It fails on a `button`, `a`, `Button`, `Link`, `SidebarMenuButton` or `TextLink` whose children are only lucide icons, unless it has `aria-label`, `aria-labelledby`, `title` or spread props.
- jsx-a11y's `control-has-associated-label` doesn't catch this, because it assumes any component child might render text.
- Controls named only by an icon get `aria-label={t(...)}` or `sr-only` text. "Switch business" is named on its link.

## Amendment (2026-12-08): dates and rupee amounts

- **Dates** are formatted only by `resources/js/lib/dates.ts`, as "4 Dec 2026, 7:07 pm" in English and "4 दिस॰ 2026, 7:07 pm" in Hindi (`en-IN` / `hi-IN`). The month is a word, so a date is never 4/12/2026, which reads as April in some places and December in others.
  - The options are spelled out (day, short month, year, 12-hour time) rather than `dateStyle`, whose output depends on the browser's ICU data.
  - Audit trails add seconds; a time alone is used only where the day is plain from the context.
  - `DateFormatsTest` names any other file that calls `Intl.DateTimeFormat`, `toLocaleString()` or `dateStyle`.
- **Whole-rupee amounts** a person types, such as the e-invoicing threshold, are shown and typed with Indian grouping (₹5,00,00,000) through `resources/js/lib/money.ts`, and stored as integer paise. The server refuses part-rupees where a setting takes whole rupees (`multiple_of:100`).

## Amendment (2026-12-08): self-hosted fonts, and an offline asset build

Context: on #58, CI's Vite build failed once with "fetch failed / ETIMEDOUT". `laravel-vite-plugin`'s fonts option was downloading Instrument Sans from fonts.bunny.net at build time, so every build, including the deploy package, depended on an outside host.

1. **The fonts are committed.**
   - Instrument Sans 400, 500 and 600 (Latin subset, woff2) are in `server/resources/fonts/instrument-sans/`, with their licence (SIL OFL 1.1, `OFL.txt`). They are the files production already served: the build produces the same content hashes.
   - `resources/css/app.css` declares them with `@font-face`, and Vite bundles them under `/build/assets`. The plugin's `fonts` option and the `@fonts` Blade directive are gone, and with them the font preload links; the fonts use `font-display: swap`.
   - Hindi text still falls back to Noto Sans Devanagari or Nirmala UI.
2. **The CSP's `font-src` is `'self'` only.**
   - `data:` is removed: no font is inlined, because each file is well over Vite's 4 KB inline limit. While the Vite dev server runs, its origin is added, as it already is for scripts and styles.
   - `SecurityHeadersTest` pins it. This replaces ADR 0017's `font-src 'self' data:`.
3. **The asset build runs with no network.**
   - `scripts/offline.sh` runs a command in a new network namespace that holds only loopback. It first checks that the internet really can't be reached, and refuses to run if it can.
   - CI's frontend build and the `build-release` action, which builds every deploy package, run `npm run build` through it. A plugin that fetches at build time now fails CI instead of an occasional deploy.
   - Dependencies (`composer install`, `npm ci`) are still downloaded before the offline step.
4. **The regular weight is preloaded** (follow-up of 8 Dec 2026). Without a preload, the first paint fell back to another font until the stylesheet had loaded and requested the font.
   - `App\Support\FontPreload` resolves 400's built URL through `Vite::asset()`, and the layout emits `<link rel="preload" as="font" type="font/woff2" crossorigin>` before the stylesheet.
   - 500 and 600 aren't preloaded. Preloading every weight would compete with the stylesheet.
   - Without a manifest, as in the backend tests, there is no preload. A font missing from the manifest is reported, and the page still renders.
   - The release smoke test checks that the URL resolves and that the file ships.

**To update a font:** replace the woff2 files and `OFL.txt` in the same PR, and keep the file names in `app.css` and `FontPreload::FONTS` in step.

## Amendment (2026-12-11): validation messages

Validation messages are sentences for a shopkeeper ("Choose a pack unit."), never Laravel's defaults with a field name in them ("The unit id field is required."). `lang/en/validation.php` and `lang/hi/validation.php` hold the rules' wording, every field's name (`attributes`), and the wording for fields that are chosen rather than typed (`custom`). A message that depends on the record, such as the item's unit, is passed to `validate()`.

`ValidationMessagesTest` reads the fields and rules from the source. It fails on a field without a name, on a rule without Hindi, and on any message with a raw field name (snake_case, or "id").
