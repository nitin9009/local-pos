# 0024. Super Admin support access

- Status: Accepted
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: build-brief.md §5 (support access for Super Admin); ADRs 0004 §8, 0014, 0015, 0017, 0018, 0019, 0023 (amendment: in-app notices)

## Context

ADR 0004 §8: a Super Admin reads tenant data only through support access, which is time-limited, carries a reason, is recorded in the audit log, and is visible to the tenant's Admin. Nitin's requirements (2 Dec 2026):
- the owner approves explicitly;
- access is read-only by default, with write as a separate, narrower approval;
- it expires automatically;
- every access is recorded in the business's own audit chain;
- the owner sees active and past sessions and can end one early;
- the Super Admin sees a banner while in support mode.

What the code already gives:
- `platform.support.access` in the permission catalogue;
- `actor_type = 'support'` in the audit log;
- `InitializeTenantFromSession`, which re-checks the session's business on every request;
- the in-app notices of the ADR 0023 amendment.

A Super Admin has no membership in the business, so `Hierarchy`-checked services refuse them whatever the Gate says. Support access needs no change there.

## Decision

### 1. Data (tenant tables, kept for the record)

- **`support_sessions`:**
  - who requested it, and a reason (20–500 characters);
  - the requested read length: 60 minutes by default, 240 at most;
  - status: `requested`, `approved`, `denied`, `expired` or `ended`;
  - `request_expires_at`: 24 hours after the request;
  - who approved or denied it and when, with the reason for a denial;
  - `access_until` = approval time + the requested minutes;
  - who ended it, when and why (`ended`, `expired`).
- **`support_elevations`** (write access, approved separately):
  - the session it belongs to, the permissions asked for, and a reason;
  - the length: 30 minutes by default, 60 at most, and never past the session's `access_until`;
  - the same request, approve, deny and end fields as sessions;
  - `first_used_at`, set by the first request that uses one of its permissions.
- **Write allowlist:** `config/support.php` `write_permissions`.
  - It ships empty. PR-10 (settings) and PR-12 (masters) add their permissions.
  - A boot-time check refuses `users.*`, `roles.*`, `devices.*`, `support.*`, PIN actions, and platform permissions in it.
- **Protection:** both tables are in `TableGuards::NEVER_DELETE`. The runtime user has SELECT, INSERT and UPDATE.

### 2. Request, approval, entry

1. **Request.**
   - The Super Admin requests access on the Tenants page (`platform.support.access`), with a reason and a length.
   - **Limits per business:**
     - at most one open session: a request waiting for approval, or an approved session still within its window. Another request is refused until it ends;
     - at most 3 requests in any 24 hours, counted from `support_sessions` (a durable count, not the cache);
     - a request still pending after 24 hours expires, as before.
   - It is recorded in the business's chain, with actor `support` and the Super Admin's ID, and in the platform chain.
   - The owner gets an in-app notice. Email comes when mail notifications exist.
2. **Approve or deny, on the business's new Support access page.** The page needs `can:support.view`.
   - **Approving needs** the owner flag, a password confirmation from the last 5 minutes, and an approver who isn't the requester.
   - **Denying needs** a reason.
   - **Both are audited.** A request still pending after 24 hours expires.
3. **Step-up.** Entering a business in support mode, and requesting write access, each need a fresh step-up.
   - The Super Admin enters their password and a current TOTP code. The step-up lasts 5 minutes.
   - A TOTP code can't be used twice (Fortify's replay cache), and attempts are rate-limited.
   - Failures are recorded in the platform chain, without what was typed.
4. **Entry.**
   - Within the window, and within 5 minutes of a step-up, the Super Admin chooses "Enter" on the Tenants page. The session stores `support.session_id` and the business.
   - `InitializeTenantFromSession` gains a second path, checked on every request: the support session must be approved, not ended, before `access_until`, belong to this user, and the business must be active. If anything fails, the business is cleared and the Super Admin is sent back to the platform pages with the reason.
   - Choosing a business normally (the tenant picker) clears `support.session_id`.

### 3. What a support session may do

- **The Gate** answers a support session from `App\SupportAccess\SupportContext` (scoped, per request):
  - read: every tenant permission ending in `.view`, and `reports.*`, except the excluded permissions below;
  - write: exactly the permissions of an approved elevation that is current now;
  - nothing else.
- **Exports and downloads are excluded from support entirely**, for both read and write access.
  - They are listed by name in `config/support.php` `excluded_permissions`. The catalogue has none today.
  - Exporting must always be its own permission (for example `reports.sales.export`), never part of a `.view` or `reports.*` permission.
  - An architecture test fails if any catalogue key that contains `export`, `download`, `backup`, `bulk` or `print` is missing from the list. A new export permission therefore can't slip into read-only support.
  - The write allowlist can't contain them either.
- **Read-only backstop.** For a request with no current elevation, middleware:
  1. writes the access audit entry;
  2. sets `SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY`;
  3. restores read-write in `finally`, before the session is saved.

  The Gate is the boundary; the backstop catches a mistake.

  Tests prove the order and the reset:
  - the access audit entry is written before READ ONLY;
  - READ ONLY is set for the rest of the request;
  - the next request on the same connection is read-write again, which guards against persistent connections and Octane;
  - on a connection outside the test's transaction, a write after READ ONLY fails with SQLSTATE 25006.
- **Write access.** The Super Admin requests write access from the banner (permissions from the allowlist, a reason, minutes). The owner approves it separately, again with a password confirmation.
- **Audit actor.** Changes made in support mode are audited with `Actor::support`, through `AuditActor::for($user)`. Services adopt it as their permissions join the allowlist.

### 4. Ending

- **End now:**
  - the owner, or any Admin with `support.view`, may end a session or an elevation, because ending only reduces access;
  - the Super Admin may end their own;
  - the end takes effect on the Super Admin's next request.
- **Automatic expiry:**
  - `support:expire` runs every minute and marks expired requests, sessions and elevations, with an audit entry each;
  - the per-request check remains the authority.

### 5. Audit and visibility

- **Every request in support mode** writes `support.access` to the business's chain before the request is handled: method, route name and session ID.
- **Request, approval, denial, entry, end and expiry** go into both the business chain and the platform chain.
- **The owner is notified in the app** (and by email later) when:
  - support access is requested;
  - the Super Admin enters;
  - write access is requested or approved;
  - write access is first used;
  - the session ends or expires.
- **The Support access page** lists pending, active and past sessions.
  - Each session shows a summary: pages viewed (its `support.access` entries) and changes made (its other support entries), with any write access.
  - Each session opens its trail: entries with `actor_type = 'support'`, the Super Admin's ID, and the session's time window.
  - Those are equality and timestamp-range filters, usable under row-level security.
  - A new index on `audit_log (tenant_id, actor_type, actor_id, occurred_at)` serves them.
  - This is a read-only view of the business's own chain, limited to support sessions.
- **New permission `support.view`:** "See, approve (owner only) and end support access to this business". The Admin role holds it through `*`. `permissions:sync` adds it, with Hindi.

### 6. Banners

- **For the Super Admin**, on every page of the business. It can't be dismissed and works from the keyboard:
  - "Support mode · Read-only (or Write: …) · {business} · ends 14:30 (in 42 min) · Request write access · End now";
  - it is announced once on entry (`role="status"`).
- **For Admins with `support.view`:** "Support is working in your business until 14:30 · View". One query, only for those users.
- **Colours:** new `--warning` and `--warning-foreground` tokens in light and dark, checked by `DesignTokensContrastTest`.

### 7. Offline and counters

Not applicable:
- support access is online and back office only;
- counter routes need a device token and a PIN session, and a support session can create neither;
- changes made in support mode reach counters through the normal pull, carrying their `support` actor.

## Consequences

- The Super Admin sees a business only with its owner's explicit approval, for a bounded time, with every request in that business's own chain.
- **Single point of approval.** If the owner is unreachable, there is no support access. That is the intent. Transferring ownership remains a Super Admin action through support (ADR 0004 §4), which itself needs approval.
- **Write support does nothing until PR-10 and PR-12** fill the allowlist. Its mechanism is tested with a test allowlist.
- **New pieces:**
  - tables `support_sessions` and `support_elevations`;
  - permission `support.view`;
  - command `support:expire`, every minute;
  - an `audit_log` actor index;
  - two tokens;
  - a tenant page and platform controls.

  Their Hindi ships in the same PR.

## Amendment (2026-12-04): Tenants list status, and changes to the allowlist

**Support status on the Tenants list.**
- Each business shows "Support request pending", "Support active until 14:30", or nothing.
- The status is read from the platform audit chain only, never from the business's own tables:
  - the latest of `support.requested`, `support.approved`, `support.denied`, `support.ended` and `support.expired` for that business in the last 25 hours decides;
  - `support.requested` carries `request_expires_at`, and `support.approved` carries `access_until`;
  - expiry is now written to the platform chain too.
- It is one query, served by a new index on `platform_audit_log (action, occurred_at)`.
- The Super Admin's controls stay on a page per business, because row-level security binds even the owner role across businesses.

**Changes to `support.write_permissions`** are a security decision every time:
- The pull request description must say, under `Support write access:`, why each added permission is safe for a Super Admin in support mode to change.
- The PR template prompts for it.
- A CI job (`support-allowlist`) fails any pull request that changes `server/config/support.php` without that line.
- `CODEOWNERS` names Nitin for `server/config/support.php`, the permission catalogue, `docs/decisions/` and `docs/security/`. It only requests his review: GitHub enforces code-owner review only if branch protection is set to require it, and a pull request opened from his own account can't satisfy that.

## Amendment (2026-12-08): after a session ends, and refused actions

From the support-access end-to-end test on the host.

- **After a session ends or expires**, the Super Admin's next request goes to that business's platform support page, with the reason shown there (`role="status"`), instead of the business picker. `SupportAccess::whyClosed()` gives the reason, read in the business's chain:
  - someone at the business ended it (named);
  - the Super Admin ended it, for example in another tab;
  - its time ran out;
  - the business is no longer active.

  Signing out still signs out.
- **Inertia requests get a full page load.** A client-side visit after the end used to leave the old page and its banner in place. `InitializeTenantFromSession` now answers an Inertia request with `409` and `X-Inertia-Location` (`Inertia::location`), so the browser loads the page in full. Other requests get a redirect: 302 for GET, 303 otherwise.
- **The platform support page passes its business as `business`, not `tenant`.** The shared `tenant` prop means "inside a business" (ADR 0019). The page's own prop of that name had put **Switch business (current: …)** in the sidebar for a Super Admin who was in no business.
- **Refused actions are recorded.** A request in support mode answered with 403 writes `support.denied` to the business's chain after the response, once READ WRITE is restored.
  - It records the method, the route name and the first permission the Gate refused in that request. Never the request's body.
  - The Gate notes every support-mode refusal in `SupportContext`. Only a 403 response makes them an entry, so checks that merely hide a button or a sidebar entry aren't recorded as refused actions.
  - The owner's summary on the Support access page counts them: pages viewed, changes made, actions refused.
