# 0011. Prettier for front-end formatting

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §6; ADR 0010

## Context

ADR 0010 removed Vite+ from the starter kit, and with it the only TypeScript formatter. PHP is already formatted by Pint. Nitin approved Prettier on 24 Nov 2026.

## Decision

1. **Packages (development only):**
   - `prettier` ^3.10 and `prettier-plugin-tailwindcss` ^0.8, at the repository root;
   - `eslint-config-prettier` ^10.1 in `server`, loaded last in `eslint.config.js`, so ESLint never fights Prettier over layout.
2. **Settings (`.prettierrc.json`)** carry over the kit's previous formatter: width 80, 4-space indent (2 for YAML), single quotes, semicolons. Tailwind classes are sorted inside `clsx`, `cn` and `cva`, using `server/resources/css/app.css` as the stylesheet.
3. **Scope (`.prettierignore`)** covers front-end code and configuration.
   - **Excluded:** all Markdown, because `docs/architecture.md` is read-only and the other documents are written by hand; PHP and Blade, which Pint formats; lock files; build output; Wayfinder's generated files; and the generated shadcn/ui components.
4. **Scripts:** `npm run format` writes and `npm run format:check` checks. CI runs `format:check` in the frontend job, before ESLint.

## Consequences

- A pull request with unformatted front-end code fails CI. Run `npm run format` before pushing.
- Markdown tables in `docs/` aren't realigned automatically. That's accepted, so that the read-only architecture document never changes.
