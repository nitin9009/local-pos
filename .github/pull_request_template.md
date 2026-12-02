## What

<!-- What changes, and why. Link the ADR. -->

## Security decisions to check

<!-- New public or self-service routes (RouteAccess), privilege-matrix changes, new secrets, new packages. Write "None" if there are none. -->

Support write access: <!-- Only if this changes server/config/support.php (ADR 0024): for each permission added to write_permissions, why it is safe for a Super Admin in support mode to change it. CI fails if this is empty when that file changes. Otherwise delete this line. -->

## Checklist

- [ ] Conventional Commits; CHANGELOG updated
- [ ] ADR written or amended for any new decision
- [ ] Hindi for every new string (`lang/hi.json`)
- [ ] `docs/security/asvs-l2.md` updated if security-relevant
- [ ] Query counts asserted for new lists (no N+1)

## Tests

<!-- What the tests prove, on PostgreSQL 10.23 in CI. -->
