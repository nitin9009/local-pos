# 0017. Authentication, session and HTTP security baseline

- Status: Accepted
- Date: 2026-11-26
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §6 (OWASP ASVS 4.0 Level 2); architecture.md §9; ADRs 0004, 0007, 0008, 0012, 0015

## Context

Brief §6 requires:
- passwords of at least 12 characters, with a breached-password check;
- TOTP two-factor sign-in for Super Admin, Admin and Accountant;
- login rate limiting and lockout;
- an idle session timeout;
- secure, HttpOnly, SameSite cookies;
- CSP, HSTS and the other security headers.

The starter kit (ADR 0008) brings Fortify with confirmed TOTP and a per-email-and-IP login limit. Its defaults fall short of that:
- password rules apply only in production, and add composition rules that ASVS 2.1.9 advises against;
- "remember me" is on;
- sessions last 120 minutes, with no absolute limit;
- the page template has inline scripts without a nonce;
- there are no security headers;
- user IDs are `bigint`, while every other key and every audit actor is a UUIDv7 (TDR-5, ADR 0015).

## Decision

1. **Passwords** (ASVS 2.1), the same in every environment:
   - 12 to 128 characters;
   - not breached, checked with Have I Been Pwned's k-anonymity range API;
   - no composition rules.

   Tests fake the breach API and block every other outgoing request.
2. **Sign-in limits** (ASVS 2.2.1):
   - 5 attempts a minute per email and IP;
   - 10 per 15 minutes per email from any IP.

   Emails are compared case-insensitively. Exceeding either limit is a **lockout**: a form error with the wait time, not a 429 page, and an `auth.locked_out` audit entry. Fortify's existing limit of 5 two-factor codes a minute stays.
3. **No "remember me."** The checkbox is removed and the flag is ignored at sign-in, because a long-lived cookie would outlast both session limits.
4. **Sessions** (ASVS 3.3, 3.4):
   - a **30-minute idle timeout** (`SESSION_LIFETIME`);
   - a **12-hour absolute limit** from sign-in (`SESSION_ABSOLUTE_LIFETIME`, enforced by `EnforceAbsoluteSessionLifetime`);
   - HttpOnly, SameSite=Lax cookies, encrypted session data;
   - in staging and production, `SESSION_SECURE_COOKIE=true` and the `__Host-` cookie prefix.
5. **Two-factor sign-in is required** where `User::mustUseTwoFactor()` says so. Today that's Super Admins (`users.is_super_admin`). PR-07 adds Admins and Accountants, when roles exist.
   - Until it is **set up and confirmed**, `RequireTwoFactor` allows only the security page, Fortify's two-factor and password-confirmation routes, email verification and sign-out.
   - `is_super_admin` is never mass-assignable.
6. **The first Super Admin** is created on the server with `php artisan platform:create-super-admin <email> <name>`, because tenants are invite-only and nobody can sign up (ADR 0012).
   - The password is entered hidden, twice, and checked against the policy.
   - The email counts as verified.
   - Two-factor setup is forced at the first sign-in.
7. **Security headers on every response** (ASVS 14.4), `SecurityHeaders`:
   - **CSP:**
     - `default-src 'self'`;
     - `script-src 'self' 'nonce-…'`, with a new nonce per response. Vite's tags and the inline theme script carry it;
     - `style-src 'self' 'unsafe-inline'`, because the toast library injects a `<style>` element without a nonce. Style injection is far less dangerous than script injection;
     - `img-src` and `font-src` `'self' data:`, `connect-src 'self'`;
     - `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`, `frame-ancestors 'none'`;
     - `upgrade-insecure-requests` on HTTPS.
   - **HSTS:** one year, `includeSubDomains`, sent on HTTPS only.
   - **Others:** `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Cross-Origin-Opener-Policy: same-origin`, and a `Permissions-Policy` that denies camera, microphone, geolocation, payment, USB, serial and Bluetooth.
   - `CSP_REPORT_ONLY=true` is an emergency switch only.
8. **Audit** (ADR 0015), in the platform chain, because users are global (ADR 0007):
   - **Sign-in events:** `auth.signed_in`, `auth.signed_out`, `auth.sign_in_failed` (with the email tried), `auth.locked_out`, `auth.two_factor_failed` and `auth.password_reset`.
   - **Changes to users, from any path:** `user.created`, `user.email_changed`, `user.renamed`, `user.password_changed`, `user.two_factor_enabled`, `user.two_factor_disabled`, `user.recovery_codes_regenerated`, `user.super_admin_changed` and `user.deleted`.
   - Each entry records the IP address and user agent. Passwords and two-factor secrets are never recorded.
9. **Users get UUIDv7 keys** (`users.id`, `sessions.user_id`), and emails are unique regardless of case (a unique index on `lower(email)`). The conversion is deterministic, and no user can exist yet.

## Consequences

- Staff are signed out after 30 minutes idle and 12 hours in total. Counter cashiers use device PINs (PR-09), not these sessions.
- **Breach check:** when Have I Been Pwned is unreachable, Laravel's check lets the password through rather than blocking every password change. The rest of the policy still applies.
- **ASVS mapping:** `docs/security/asvs-l2.md` maps the ASVS Level 2 items this covers, and lists what later PRs cover.
- **The CSP isn't yet tested in a browser** by CI. Check the deployed pages after merge, and use `CSP_REPORT_ONLY` only if something breaks.
