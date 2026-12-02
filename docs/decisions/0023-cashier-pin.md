# 0023. Cashier PIN sign-in at a registered counter

- Status: Proposed
- Date: 2026-12-03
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

- **Exactly 6 digits.** Refused:
  - all one digit;
  - straight runs up or down (`123456`, `987654`);
  - repeated pairs or triples (`121212`, `123123`);
  - a short list of the most common PINs (`112233`, `159753`, `102030` and the like);
  - the cashier's previous PIN.

  The refusal is translated.
- **`cashier_pins`**, a tenant table with one row per membership, never deleted. It holds:
  - `pin_hash`: bcrypt of `HMAC-SHA256(PIN_PEPPER, membership_id ":" PIN)`, as hex. Binding to the membership means two cashiers with the same PIN have unrelated hashes;
  - `pepper_version`;
  - `pin_version`: incremented on every set, reset or change;
  - `must_change` and `temporary_expires_at`;
  - `set_by` and `set_at`;
  - the lock state (§4).
- **`PIN_PEPPER`** is 32 random bytes (base64) in the shared `.env` only. It is never in the database, git, logs or chat, so a copy of the database alone can't be used to try PINs. bcrypt adds cost if both leak.
- **Without a valid pepper, `/up` answers 503.** The deploy's health gate then rolls the release back, instead of serving a counter that can't sign anyone in. CI sets a test value; staging and production need theirs before this PR is merged.
- **Rotation, when needed** (runbook): set `PIN_PEPPER_PREVIOUS` to the old value and `PIN_PEPPER` to a new one. A successful sign-in rehashes under the new version. Cashiers who don't sign in get a reset.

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
| Per cashier | 5 wrong PINs in a row | Locked for 15 minutes | The `cashier_pins` row |
| Per cashier | 10 wrong PINs in 24 hours | Locked until an Admin resets the PIN | The `cashier_pins` row |
| Per device | 10 failed sign-ins in 15 minutes, any cashier | PIN entry paused on that device for 15 minutes | Rate limiter (database cache) |

- A cashier's lock is stored in their PIN row, so clearing the cache never unlocks anyone. The device pause is a second layer and may live in the cache.
- A successful sign-in clears the in-a-row count but not the 24-hour count.
- Audited in the tenant chain: each lock (with its reason), each device pause, every set, reset and change, and each session start and end. A single wrong PIN is counted and logged, never audited one by one. The PIN is never logged anywhere.

### 5. Setting and resetting PINs

- **Admins set or reset a PIN on the People page** ("Set PIN" / "Reset PIN").
  - It needs `users.manage` and `Hierarchy::assertCanManageMember`, so only someone above the cashier can do it.
  - The server makes a temporary PIN that passes the rules and shows it once (flash, like recovery codes and sign-up codes). It is valid for 24 hours, `must_change` is set, and any lock is cleared.
  - The reset increments `pin_version` and ends the cashier's open counter sessions. It is audited without the value.
- **The cashier changes the PIN at the counter**, with the current one: `PUT /api/v1/counter/pin`, audited.
- **Other events that end sessions:**
  - deactivating a membership, or removing the role that covered the counter, ends its sessions at the next request;
  - revoking a device (ADR 0022) also ends that device's sessions, in the same transaction.

### 6. How this works offline at the counter (Phase 2 contract)

- **Only cashiers who signed in online on this device in the last 7 days** can sign in offline. The window is the device's `offline_until`.
- **A local verifier, not the server's hash.**
  - After each online sign-in, the counter stores an HMAC of the PIN under a key held in the TPM (Windows CNG, non-exportable), with `pin_version`, inside the SQLCipher database.
  - The pepper never leaves the server.
  - A copied database file can't be tried without that PC's TPM.
- **The same limits apply locally** (5 in a row, 10 a day, 10 per device in 15 minutes). An offline lock lasts until the counter is back online.
- **Sessions and failures recorded offline go through the outbox.** They are audited with the device as actor, the device's sequence number, and the counter's own time, marked as device time.
- **Revocations arrive first on every pull:** a changed `pin_version`, deactivated memberships and removed assignments. The counter wipes those cashiers' local verifiers before anything else. An old PIN or a removed cashier therefore works offline only until the next sync, and never beyond the 7-day window.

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

- **New secret:** `PIN_PEPPER`, set by Nitin in `~/apps/local-pos/shared/.env` before this PR is merged. Otherwise `/up` fails and the deploy rolls back. Changing it later without the rotation steps invalidates every PIN.
- **New tables:**
  - `cashier_pins` and `counter_sessions` are tenant tables made with `TenantSchema`;
  - `cashier_pins` is never deleted;
  - `counter_sessions` rows are ended, not deleted, and pruning old ones is left for later.
- **Privilege matrix:** `cashier_pins` is SELECT, INSERT, UPDATE. `counter_sessions` keeps the defaults.
- **Same PR:** the ADR 0022 amendment's contract step. Revoke the runtime user's SELECT, UPDATE and DELETE on `device_enrolments`, add `guard_delete`, and move tests onto the functions.
- **Cost:** the People page and invitations gain the counter choice for Cashiers, and the Hindi for all new strings ships in the same PR. Sign-in costs one bcrypt run (about 100–250 ms on the host), the same for success and failure.
- **Open for the counter phase:** cashiers who have no email address. Sign-in is invite-only by email (ADR 0012, ADR 0020). Nothing here depends on it.
