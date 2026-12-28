# 0023. Cashier PIN sign-in at a registered counter

- Status: Accepted, amended 2026-12-22 (offline PIN events, ADR 0039)
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: architecture.md security table ("cashiers use a PIN on a registered counter"), §8 (offline sync); build-brief.md §5; ADRs 0004, 0014, 0015, 0017, 0018, 0021, 0022

## Context

Cashiers sign in at the counter with a short PIN, not a password and second factor (ADR 0004, ADR 0017). The brief allows a PIN only on a registered device. ADR 0022 now gives each counter PC a key it can't export and an hour-long token.

What shapes the decision:

- **A 6-digit PIN has only 10⁶ values.** A hash alone can be reversed by trying every value, in minutes, by anyone holding the database. The PIN must not be checkable with the database alone, and guessing online must stop after a few tries.
- **Cashiers are assigned to counters, or to every counter of a branch.** The `counter` role scope exists (ADR 0018), but `membership_roles` has no counter column yet, and the People page leaves counter roles out.
- **A cashier session is weaker than a back-office session.** It must carry only counter permissions, never the back office, even when the person also holds a Manager role.
- **Every query from India crosses to US East**, so per-request checks have to stay small.
- The counter app is Phase 2. This ADR fixes the server, the API contract and how the counter must behave offline.

## Decision

### 1. Cashier assignments at a counter or a branch

- **`membership_roles.counter_id`**, nullable (expand migration):
  - it has a composite foreign key `(tenant_id, branch_id, counter_id)` to a new unique key `(tenant_id, branch_id, id)` on `counters`, so a counter assignment always records the counter's own branch;
  - CHECK: `counter_id IS NULL OR branch_id IS NOT NULL`.

  The assignment unique index is rebuilt to include `counter_id`. The old index can't stay: it would refuse the same role at two counters of one branch.
- **A counter-scoped role (Cashier) is given at a branch, which covers all its counters, or at one counter.** `MembershipService::assertScopeFits` accepts a Branch or a Counter for it. The People page and invitations offer it with a branch, then an optional counter.
- **`TenantAccess::covers` learns counters.**
  - An assignment with `counter_id` covers only that counter, and models with that `counter_id` such as a device. It never covers the whole branch or company.
  - A Counter target resolves through its branch, so company- and branch-scoped assignments cover it as expected.
  - `coversAssignment` (for hierarchy checks): a branch scope contains its counters; a counter scope contains only itself.

### 2. The PIN and how it is stored

**The PIN policy** (`PinPolicy`, one place for every check; each refusal is translated and names the rule):

- **6 to 8 digits.** Counter keypads are numeric.
- **Refused:**
  - all one digit (`000000`, `777777`);
  - straight runs up or down (`123456`, `987654`, `01234567`);
  - repeated pairs or triples (`121212`, `123123`);
  - a short list of the most common PINs (`112233`, `159753`, `102030`, `147258` and the like);
  - anything that reads as a calendar date:
    - 6 digits: `DDMMYY` or `MMDDYY`;
    - 8 digits: `DDMMYYYY`, `MMDDYYYY` or `YYYYMMDD`.

    This shuts out birthdays, at the cost of about 7% of 6-digit PINs;
  - the cashier's last 3 PINs;
  - a code where the cashier is assigned: a branch's `code`, and a counter's code once counters have one. It is compared as typed.
- **Temporary PINs** made by the server pass the same rules.

**The hash** (`PinHasher`):

- **`pin_hash = bcrypt(hex(HMAC-SHA256(pepper_v, membership_id ":" PIN)))`.**
  - Hex, 64 characters. The raw binary HMAC never reaches `password_hash()`: bcrypt stops at a NUL byte and ignores input past 72 bytes. Hex has neither problem.
  - Binding to the membership means two cashiers with the same PIN have unrelated hashes.
  - Tests cover it:
    - the bcrypt input is always 64 hex characters;
    - two PINs whose raw HMACs both begin with a NUL byte (found by search under the test pepper) don't verify against each other.
- **`cashier_pins`** is a tenant table with one row per membership, never deleted. It holds:
  - `pin_hash` and its `pepper_version`;
  - `previous_pins`: the last 3 hashes, each with its pepper version, for the reuse rule;
  - `pin_version`: incremented on every set, reset or change;
  - `must_change` and `temporary_expires_at`;
  - `set_by` and `set_at`;
  - the lock state (§4).

**Versioned peppers:**

- **Where they live.**
  - Peppers are `PIN_PEPPER_V1`, `PIN_PEPPER_V2`, …, each 32 random bytes (base64), in the shared `.env` only. They are never in the database, git, logs or chat, so a copy of the database alone can't be used to try PINs. bcrypt adds cost if both leak.
  - `PIN_PEPPER_VERSION` (default `1`) names the current one.
  - `config/pins.php` reads versions 1 to 9, so `config:cache` keeps them.
- **Each hash records the version it was made with, and is verified with that version.** After a successful sign-in under an older version, the PIN is rehashed under the current version, in the same transaction. That moves its `previous_pins` entries too, as far as they can be.
- **A wrong pepper is caught before release.**
  - `pin_peppers` is a platform table holding, per version, `HMAC-SHA256(pepper, "local-pos/pin-pepper-check")` and when it was first seen. It holds no secret.
  - The deploy runs `pins:pepper-check` before activation, next to `db:privileges:check`. The check:
    - records a version the first time it appears;
    - fails, so the release isn't activated, when the current pepper is missing or shorter than 32 bytes, or when any stored version's check value no longer matches.

  A typo or a regenerated pepper therefore stops the deploy instead of silently invalidating every PIN.
- **`/up` answers 503 if the current pepper is missing**, so a release that slipped past the deploy check is rolled back by the health gate.
- **Rotation (runbook):**
  1. Add `PIN_PEPPER_V{n+1}` to the shared `.env`. Keep `V{n}`.
  2. Set `PIN_PEPPER_VERSION={n+1}` and deploy, or run `config:cache`. The deploy's pepper check records the new version.
  3. Sign-ins move PINs to the new version as they happen. `pins:pepper-status` shows how many PINs are still on each version, counted per business through `TenantContext`.
  4. When a version reaches zero, or after a cut-off you choose, reset the remaining PINs ("Reset all PINs", §5, per business). Only then remove `PIN_PEPPER_V{n}`.

  Removing a version that still has PINs makes them fail closed: the cashier is told to ask for a reset, and the error is logged.

### 3. Signing in at the counter

1. **The counter lists who may sign in there.**
   - `GET /api/v1/counter/cashiers` needs the device ability `pin-login`.
   - It returns members whose active assignments cover this device's counter and include at least one counter permission.
   - For each: membership ID, name, whether a PIN is set, and `pin_version`.
2. **The cashier picks their name and enters the PIN.**
   - `POST /api/v1/counter/sessions` with `membership_id` and `pin`.
   - Checks, in order:
     1. the device's PIN entry isn't paused (§4);
     2. the membership and user are active;
     3. an assignment covers this counter;
     4. a PIN is set and, if temporary, not expired;
     5. the cashier isn't locked;
     6. the PIN matches.
   - Every refusal before the match costs the same bcrypt run against a dummy hash, and gives the same "PIN sign-in failed" answer. This covers an unknown, unassigned or deactivated cashier and a cashier with no PIN. Only a lock is named, because the name was already on the list.
3. **A successful sign-in opens a counter session.**
   - `counter_sessions` is a tenant table holding the device, the membership, a session token stored as SHA-256, the start time, the last activity, and the end time with its reason.
   - Its token travels as `X-Counter-Session: {id}|{secret}`, alongside the device's bearer token.
   - The session belongs to that device only.
4. **What a session may do.**
   - Only the counter permissions (`sales.bill`, `sales.return`, `sales.void`, `sales.approve`, `shifts.own`, `shifts.approve`), and only those the person's roles hold at this counter. Limits come from the same roles.
   - A Manager signing in by PIN gets no back-office access through it.
   - With `must_change`, the session may only change the PIN or sign out.
5. **Timeouts.**
   - The session ends after 5 minutes idle; later this becomes a branch setting (PR-10). `last_activity_at` is written at most every 30 seconds.
   - It also ends 12 hours after it started, and when the counter locks its screen (`DELETE /api/v1/counter/sessions/current`).
6. **Checked again on every request.** The device is active (ADR 0022), and the session is open, belongs to this device, and is not idle or past 12 hours. The membership is still active and still covered at this counter; this reuses `TenantAccess`'s 5 queries. A failed check ends the session, with its reason.

### 4. Limits and lockouts

| Limit | Default | Effect | Where it's kept |
| --- | --- | --- | --- |
| Per cashier | 5 wrong PINs in a row | Locked for 5 minutes. Each further lock doubles it (10, 20, 40), up to 60 minutes | The `cashier_pins` row: wrong-in-a-row count, lock level, `locked_until` |
| Per device | 10 failed sign-ins in 15 minutes, any cashier | PIN entry paused on that device for 15 minutes | Rate limiter (database cache) |

- **Escalation.**
  - A lock starts the in-a-row count again. The next 5 wrong PINs lock for twice as long, up to an hour.
  - A successful sign-in clears both the count and the lock level.
  - Once escalated, a cashier's PIN can be guessed at most 5 times an hour. On top of the PIN rules and the device pause, that replaces the "10 in 24 hours, then reset" rule of the first draft.
- **Admin unlock.** "Unlock PIN" on the People page, with `users.manage` and `Hierarchy::assertCanManageMember`, clears the lock and the lock level at once. It is audited as `cashier.pin_unlocked`. A reset (§5) also unlocks.
- **Where it's kept.** A cashier's lock is stored in their PIN row, so clearing the cache never unlocks anyone. The device pause is a second layer and may live in the cache.
- **Audit.**
  - Audited in the tenant chain: each lock (with its level and duration), each unlock, each device pause, every set, reset and change, and each session start and end.
  - A single wrong PIN is counted and logged, never audited one by one.
  - The PIN is never logged anywhere.

### 5. Setting and resetting PINs

- **Admins set or reset a PIN on the People page** ("Set PIN" / "Reset PIN").
  - It needs `users.manage` and `Hierarchy::assertCanManageMember`, so only someone above the cashier can do it.
  - The server makes a temporary PIN that passes the rules and shows it once (flash, like recovery codes and sign-up codes), with the same "destroy after use" note.
  - Any lock is cleared.
  - **Temporary PINs expire 24 hours after they are issued if unused.** An expired one is refused like any wrong PIN, and the cashier is told to ask for a new one.
  - At first use, the PIN must be changed: the session it opens may only change the PIN or sign out.
  - The reset increments `pin_version` and ends the cashier's open counter sessions. It is audited without the value.
- **The cashier changes the PIN at the counter**, with the current one: `PUT /api/v1/counter/pin`, audited.
- **"Reset all PINs": the disaster path.**
  - If a pepper is lost (the `.env` is gone and there's no copy), every PIN made with it is invalid, and nobody can recover them. The pepper check (§2) stops deploys until the missing version is restored or deliberately retired.
  - In each business, someone with `users.manage` for the whole business (the Admins) can then use "Reset all PINs" on the People page. It needs a password confirmation from the last 5 minutes and a reason.
  - In one transaction it:
    - gives every cashier the Admin may manage a new temporary PIN (24 hours, must change);
    - clears locks;
    - increments every `pin_version`;
    - ends all counter sessions in the business.
  - The temporary PINs are shown once, as a list the Admin can print and hand out. The list says, in the interface language, "Destroy this list after each cashier has changed their PIN".
  - It is audited as one business-level entry, `cashier.pins_reset_all`, with the reason and the count, plus one `cashier.pin_reset` per cashier, never with values.
  - The same action serves the last step of a pepper rotation (§2).
  - The runbook asks Nitin to keep a copy of each pepper in his password manager, so this path stays a last resort.
- **Other events that end sessions:**
  - deactivating a membership, or removing the role that covered the counter, ends its sessions at the next request;
  - revoking a device (ADR 0022) also ends that device's sessions, in the same transaction.

### 6. How this works when the counter is offline (Phase 2 contract)

**Offline PIN sign-in is allowed**, because stores must be able to change cashiers during an internet outage. It is allowed only under these rules, which the counter app must meet before it ships.

- **Who.** Only a cashier who signed in online on this device within the last 7 days, and while the device's lease (`offline_until`, ADR 0022) is still valid. Anyone else can't sign in until the counter is online. The cashier already signed in stays signed in, subject to the idle and 12-hour limits counted on the device.
- **What the counter keeps.** The server never sends its PIN hash or the pepper. After each successful online sign-in, the counter itself:
  - computes `HMAC-SHA256(K_device, membership_id ":" PIN)`, where `K_device` is a non-exportable key in the OS keystore:
    - on Windows, a TPM-backed key from the **Microsoft Platform Crypto Provider** where the PC has a TPM 2.0;
    - otherwise the Microsoft Software Key Storage Provider, still marked non-exportable;
  - stores that verifier, with `pin_version`, inside the SQLCipher database.

  The verifier is wrapped by the device key in the keystore. A copied database file can't be tried without that PC's keystore.
- **Local lockout, enforced on the device, with identical rules.**
  - 5 wrong in a row locks for 5 minutes, doubling per repeat up to 60. 10 failures per device in 15 minutes pause PIN entry.
  - Counts and locks are kept in the encrypted database, each failure numbered with the device's sequence.
  - Lock times run on the OS monotonic clock, never the wall clock. After a restart, a lock in progress starts its full time again. Changing the system clock or rebooting can therefore never shorten a lock.
  - A cashier locked offline stays locked until the counter is online again and the server's state decides.
  - Failures and offline sessions go through the outbox and are audited with the device as actor, its sequence number, and the counter's own time, marked as device time.
- **When the local cache is cleared.** All verifiers are wiped:
  - for every cashier, when the device is revoked or rejected: the next server answer is 401 or 403 `revoked`, and the counter wipes them before anything else, keeping only the unsent outbox for upload;
  - for every cashier, when the lease expires;
  - for one cashier:
    - when the pull reports a changed `pin_version` (reset, change or "Reset all PINs"), a deactivated membership or a removed assignment. Revocations come first in every pull;
    - when that cashier's last online sign-in on this device is more than 7 days old.
- **Which keystore holds the key.**
  - The counter reports whether its keys are in the TPM or in software, as `key_protection`. The Devices page shows it.
  - This PR adds `devices.key_protection` (`tpm`, `software`, or empty when not reported) and accepts it at sign-up.
  - It is reported by the device, so it's informative only. An Admin can choose not to approve a software-only PC.
- **Residual risk, and what the TPM does and doesn't add.**
  - Someone who controls the running PC (an unlocked Windows session, or malware) can ask the keystore to compute verifiers, and so try PINs without the counter app's lockout.
  - A TPM keeps the key on the chip and limits speed: tens of operations a second, so a 6-digit PIN takes hours, not seconds.
  - The TPM's anti-hammering lockout counts only failed key authorisations. An HMAC key with no usage authorisation isn't limited by it.
  - Getting hardware lockout would mean each cashier's verifier key takes a PIN-derived usage authorisation. That lockout counter is shared with Windows Hello on the same PC, so the counter phase must test the effect before choosing it.
  - Until then, the risk is covered by revoking the device, Windows sign-in on the PC, and the 7-day window.

### 7. API contract (version 1)

| Method and path | Access | Purpose |
| --- | --- | --- |
| `GET /api/v1/counter/cashiers` | `device:pin-login` | Who may sign in at this counter |
| `POST /api/v1/counter/sessions` | `device:pin-login`; rate-limited | Membership ID and PIN → session token, `expires_at`, idle seconds, `must_change`, permissions, limits |
| `GET /api/v1/counter/session` | Device and counter session | The session's person, permissions and limits; also the heartbeat |
| `PUT /api/v1/counter/pin` | Device and counter session | Current PIN and new PIN |
| `DELETE /api/v1/counter/sessions/current` | Device and counter session | Sign out or lock |

- The `pin-login` ability is added to counter tokens. Tokens issued before then gain it at their next hourly refresh.
- `RouteAuthorizationTest` keeps every route behind `device:`.

## Consequences

- **New secret:** `PIN_PEPPER_V1`, with `PIN_PEPPER_VERSION=1` optional because it's the default. Nitin sets it in `~/apps/local-pos/shared/.env` before this PR is merged and keeps a copy in his password manager. Without it, the deploy's pepper check fails and the release isn't activated. Replacing it without the rotation steps is refused by the same check.
- **New tables:**
  - `cashier_pins` and `counter_sessions` are tenant tables made with `TenantSchema`;
  - `pin_peppers` is a platform table of check values;
  - `cashier_pins` and `pin_peppers` are never deleted;
  - `counter_sessions` rows are ended, not deleted, and pruning old ones is left for later.
- **Privilege matrix:**
  - `cashier_pins` is SELECT, INSERT, UPDATE;
  - `pin_peppers` is SELECT, INSERT;
  - `counter_sessions` keeps the defaults.
- **Same PR:** the ADR 0022 amendment's contract step. Revoke the runtime user's SELECT, UPDATE and DELETE on `device_enrolments`, add `guard_delete`, and move tests onto the functions.
- **Cost:** the People page and invitations gain the counter choice for Cashiers, and the Hindi for all new strings ships in the same PR. Sign-in costs one bcrypt run (about 100–250 ms on the host), the same for success and failure.
- **Open for the counter phase:** cashiers who have no email address. Sign-in is invite-only by email (ADR 0012, ADR 0020). Nothing here depends on it.

## Amendment (2026-12-03): explicit counter roles, lockout alert, in-app notices

**Explicit counter roles.**
- Who may sign in: only through a role with the counter scope (Cashier, or a custom counter role) given for that counter or its branch. Holding sales permissions elsewhere isn't enough, and that includes Admins and Managers.
- What the session can do: once that gate is passed, the session carries the counter permissions of every role that applies at that counter. A Manager who is also a Cashier there can therefore approve; nobody gets back-office permissions.
- PINs: the same rule decides who may have one (Set PIN, Reset all PINs) and who is listed at a counter (`CounterAccess::mayUse`, `isCashier`).

**Lockout alert.**
- Trigger: a cashier's 3rd PIN lock within 24 hours.
- Effect: every active Admin of the business gets an in-app notice, and `cashier.pin_lockout_alert` goes into the tenant audit chain. At most one alert per cashier per 24 hours.
- Counting: locks are counted from the audit chain by subject and a time range, served by a new index on `audit_log (tenant_id, subject_id, occurred_at)`. Equality and a timestamp range keep it usable under row-level security.
- Email follows when mail notifications exist.

**In-app notices.**
- A tenant table, `notices`, made with `TenantSchema`, not Laravel's `notifications`. Laravel's table is keyed by user across tenants, so the runtime user could read every business's notices.
- Each notice has a recipient membership, a kind, display data (names and counts, never a secret), and a read time.
- Old notices are deleted after 90 days by `notices:prune`, business by business.
- The bell in the header shows the unread count, at one query per tenant page. The page query caps rise by one for it.
- The Notices page lists and marks only the member's own notices (`RouteAccess::SELF_SERVICE`).
- Support access (ADR 0024) uses the same mechanism.

## Amendment (2026-12-22): offline PIN events arrive by the push (ADR 0039)

- §6's failures and offline sessions arrive as `pin_event` entries of the counter's push. They are audited with the device as actor and its sequence number as `cashier.pin_failed_offline`, `cashier.pin_locked_offline`, `counter_session.started_offline` and `counter_session.ended_offline`.
- Each entry keeps **both the device's time and the server's receipt time**; the device's is marked as such and never trusted for a decision. A PIN is never sent or audited.
- The alert for a cashier locked out offline comes with S8.

## Amendment (2026-12-28): the offline check, decided for A2-2

Nitin's decisions (27 and 28 Dec 2026), to be built in A2-2:

- **TPM PCs keep §6's keyed check:** the verifier is `HMAC-SHA256(K_device, membership_id ":" PIN)` under a key in the TPM. If the Platform Crypto Provider can't make an HMAC key through CNG, the keyed function is an RSA signature in the TPM with **PKCS#1 v1.5 padding** (deterministic, so the same PIN gives the same verifier), never PSS; the verifier is the SHA-256 of the signature. A test checks that the same PIN gives the same verifier twice, and A2-2's pull request says which path the TPM took.
- **Software-key PCs add Argon2id under the HMAC:** the verifier is `HMAC(K_device, Argon2id(PIN, a random salt per cashier))`, tuned to about 250 ms a check on the reference PC. Why: in the software store the key is protected only by the Windows user's DPAPI, and so is the database key. Someone who can run code as that user, or an administrator, can copy both and test all million 6-digit PINs offline in under a second; with Argon2id, it takes days of computing per cashier. TPM PCs don't need it: the key never leaves the chip, which is slow anyway.
- The `argon2` crate needs Nitin's approval before it is downloaded: its exact version, every helper crate with version and licence, and whether `digest` 0.10 joins the 0.11.3 already in `Cargo.lock`.
- Lockouts work offline as §6 says; PIN changes come only from the server.

## Amendment (2026-12-28): the offline check as built (A2-2)

What A2-2 built, against §6 and the amendment above.

- **Which keyed function the TPM gave.** On the dev PC, both the TPM (Microsoft Platform Crypto Provider) and Windows' software store (Microsoft Software Key Storage Provider) refuse to make an HMAC-SHA256 key through CNG: `0x80090029 The requested operation is not supported.` So the PIN key is RSA-2048, signing with **PKCS#1 v1.5** padding over a SHA-256 digest, never PSS; the verifier is the SHA-256 of the signature. The signature is hashed before it is stored because anyone can read the RSA public key from the store, and with it a stored signature could be checked against every PIN offline, without this PC's key store; a hash can only be matched by signing again with the key. A test checks the stored verifier is never the signature nor any part of it (`the_stored_verifier_is_a_hash_of_the_signature_never_the_signature`, and against real keys in `cng`). A test makes a real key in each store and checks the same PIN gives the same value twice and another PIN a different one (`cashiers::tests::cng`; the TPM one runs by hand). The app still tries HMAC first, so a PC whose store can make one uses it; the log line "The PIN key was made" says which function it got and why HMAC wasn't used.
- **The software store can't do HMAC either.** So on a software-key PC the check is the same RSA PKCS#1 v1.5 signature with Argon2id inside, not a literal HMAC: `SHA-256(RSA-PKCS1(K_device, Argon2id(membership_id ":" PIN, salt)))`. This changes nothing the amendment above relies on: the key still can't be exported, the function is still deterministic, and Argon2id still makes each try cost what it did. Nitin accepted this on 28 Dec 2026, for software-key PCs and the TPM fallback alike, resting on the verifier being the signature's SHA-256.
- **The input.** On a TPM PC, SHA-256 of the label `local-pos/pin-check/v1`, a newline, then `membership_id ":" PIN`. On a software-key PC, Argon2id (version 0x13, 32 bytes) of `membership_id ":" PIN` under 16 random bytes made anew at each online sign-in.
- **Argon2id's cost:** 64 MiB, 3 passes, 1 lane. On the dev PC it takes 279 ms (median of 7, release build); the reference PC's figure is still to come (runbook `counter-pin-check.md`). Each check stores its own cost, so a later release can change it without wiping anyone, and a stored cost above 1 GiB or 16 passes is refused as damaged.
- **The PIN key** is one per device sign-up, named `com.adaptiveenterprisesolutions.localpos.counter.pin.v1:<device ID>`, in the same store as the device key. The device loop makes it once the device is approved, on its own thread, since a TPM can take seconds to make an RSA key; the first online sign-in makes it if that comes first. A revoke or rejection deletes it after the checks are wiped.
- **When the offline check is used.** A sign-in always goes to the server first; the offline check is used only when the server can't be reached: no answer, a timeout, or a 5xx. Any other answer decides, a wrong PIN or a lock included.
- **What it keeps** (`pin_checks`, in the encrypted database): the verifier, the salt and cost on a software-key PC, the `pin_version` from the server's cashier list at that sign-in, the time of the sign-in by the device's clock, and the counter permissions and limits that sign-in had. An offline session gets those permissions. No check is kept for a session that must change its PIN: a temporary PIN never works offline.
- **Lockouts offline: locked until online** (Nitin's decision, 28 Dec 2026). 5 wrong PINs in a row offline lock that cashier offline, and every offline sign-in for them is then refused, their PIN unchecked, until an online sign-in, where "the server's state decides" (§6). No offline lock runs out with time: pulling the network cable is enough to force the offline check, so the offline lock is the only brake on guessing there. §4's and §6's lock times therefore apply online only. The cashier sees "Locked: too many wrong PINs. Connect the counter to the internet, or ask another cashier to sign in." The lock is kept in `pin_lockouts` (wrong in a row, and locked), so a restart keeps it and no clock touches it. An offline success clears the wrong-in-a-row count. The device's pause (10 failures in 15 minutes, any cashier, for 15 minutes) runs on the monotonic clock, kept in `meta`; a pause and the failures still in the window begin their full time again when the app starts. Refusals while locked or paused aren't counted as failures.
- **The 7 days** are counted by the device's clock against the latest time it has seen (the lease's rule), so moving the clock back can't keep a check alive. A check dated more than 7 days ahead is wiped too.
- **Wipes:** the pull drops a check in the same transaction as the new cashier list, when the cashier is missing, has no PIN, or has another `pin_version`; every round of the device loop sweeps checks older than 7 days, and all of them once the lease has expired; a revoke or rejection wipes every check and lockout with everything pulled. The PIN events stay for the push.
- **Events:** `pin_failed_offline`, `pin_locked_offline` (with `until: online`), `session_started_offline` and `session_ended_offline` (with the reason: signed out, idle, expired, or the device no longer approved) wait in `pin_events`, numbered in order, at the device's own time, for A6's push. Never a PIN.
- **The session** ends after its idle time (the server's answer online; 5 minutes offline) without a key or a click, and 12 hours after it began, counted on the monotonic clock. An online session's heartbeat (`GET /counter/session`) goes at most every 30 seconds; if the server has ended it, it ends on the counter too. Signing out tells the server in the background.
