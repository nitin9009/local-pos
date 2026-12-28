# 0022. Counters and devices: sign-up, approval, keys and tokens

- Status: Accepted, with the sign-up code amendment (2026-12-03), one device per counter (2026-12-22, ADR 0037), the `sync` ability (2026-12-22, ADR 0038) and signed batches (2026-12-22, ADR 0039)
- Date: 2026-12-08
- Deciders: Nitin (product owner)
- Relates to: architecture.md TDR-5, TDR-9, ADM-04, §8 (offline sync), security table; build-brief.md §5 (Cashier PIN only on a registered device); ADRs 0004, 0005, 0014, 0015, 0016, 0018, 0021

## Context

The architecture gives each counter, PWA and connector its own revocable Sanctum token, stored as a SHA-256 hash (TDR-9). Cashiers use a PIN only on a registered counter. ADR 0005 pulled device management (ADM-04) into milestone 1. The counter app (Tauri) is Phase 2, so this milestone builds only the server side, the back-office page and the API contract. That contract must not block the offline design.

Facts that shape the decision:

- **The host has no sodium extension (H3)**, so Ed25519 through libsodium isn't available. The `openssl` extension is installed. Checked locally on PHP 8.4 with OpenSSL 3.0: an ECDSA P-256 signature verifies with only the public key, and a changed message fails.
- **ECDSA P-256 is the curve every target can keep in hardware.** TPM 2.0 requires it; Windows CNG supports it with non-exportable keys; WebCrypto supports it with non-extractable keys in every current browser. Ed25519 is optional in TPM 2.0.
- **A bearer token alone can be copied.** A token issued from a key the device can't export, and short-lived, limits a copied token to its lifetime.
- **The device's tenant is unknown when a request arrives.** The token or sign-up code must lead to the tenant before row-level security lets the server read the device. This is the same problem login has (ADR 0007).
- **Every query from India crosses to US East.** Sanctum writes `last_used_at` on every authenticated request, which counters that sync every few seconds can't afford.
- `devices.manage` and the `counter` role scope already exist (ADR 0018). `audit_log.actor_type` already allows `device`.

## Decision

### 1. Counters

- `counters` is a tenant table, created with `TenantSchema` and composite foreign keys to its branch.
- Counters can be added, renamed and archived. They are never deleted (`NEVER_DELETE`).

### 2. Devices

- `devices` is a tenant table. It holds:
  - branch and counter;
  - `kind`: only `counter` for now (CHECK constraint); `pwa` and `connector` arrive with their phases, as an expand migration;
  - name and app version;
  - the **public key only**, as SPKI DER;
  - the key fingerprint;
  - status: `pending`, `active`, `rejected` or `revoked`, with who made each change, when, and the reason;
  - `last_seen_at` and `last_seen_ip`.
- Devices are never deleted (`NEVER_DELETE`). A reinstalled or replaced device signs up again, and the old one is revoked.

### 3. Sign-up (online only)

1. **An Admin creates a sign-up code for a counter.**
   - It needs `devices.manage` at that counter's branch.
   - The code is 8 characters from an alphabet without look-alike characters (about 40 bits).
   - It is shown once, stored only as a SHA-256 hash, lasts 15 minutes and works once. Creating it is audited.
   - The device types the code without knowing its tenant, so codes live in a platform table, `device_enrolments`. It holds the code hash, `enrolment_tenant_id`, the counter, the expiry and when the code was used.
   - The column is not named `tenant_id`, which `TenantTablesTest` keeps for row-level-security tables. The table holds no secret.
2. **The device creates a P-256 key pair it can't export** and sends:
   - the code;
   - its public key;
   - a proposed device ID (UUIDv7, TDR-5);
   - a name and its app version.

   The server:
   - accepts only a valid P-256 SPKI key and rejects any other algorithm or curve;
   - creates the device as `pending` and marks the code used, in one transaction;
   - writes `device.enrolled` to the tenant's audit chain with the device as actor;
   - returns the tenant ID, the device ID and the fingerprint.
3. **Fingerprint:** the first 80 bits of SHA-256(SPKI), written as 16 base32 characters in four groups. The device shows it, and the Devices page calls it the key code. To approve, the Admin types its first 4 characters as read off the PC; the page doesn't show a waiting device's key code, so approving needs a look at the PC itself. Rejecting needs a reason. This needs `devices.manage` at the device's branch, and both actions are audited.

### 4. Tokens (proof that the device holds its key)

1. **Challenge.** The device sends its tenant ID and device ID. The server returns a 32-byte nonce, valid for 60 seconds.
   - The nonce's hash is stored on the device row, so each device has at most one challenge outstanding.
   - The nonce is used up by a single `UPDATE … WHERE nonce_hash = ? AND nonce_expires_at > now()`. That is atomic, so a nonce can't be used twice, even by two requests at the same moment.
2. **Token.** The device signs this message with its private key:

   ```text
   local-pos/device-token/v1
   {tenant_id}
   {device_id}
   {nonce}
   ```

   - The signature is raw `r‖s`, 64 bytes, base64url, which is WebCrypto's format. The server converts it to DER and verifies it with `openssl_verify`.
   - Only an `active` device gets a token. A `pending`, `rejected` or `revoked` device gets 403 with that status.
   - A token lasts **1 hour** and carries abilities for its kind. In 09a the only ability is `device`; `pin-login` comes with 09b and `sync` with the counter phase.
   - The response also carries `offline_until`, 7 days from now; see §7.
3. **Storage.** Sanctum's `personal_access_tokens` table stores the token's SHA-256 hash (TDR-9), with these changes:
   - UUIDv7 primary keys, through our own token model;
   - a `device_tenant_id` column;
   - the platform-table guards (ADR 0021).
4. **Our own `device` guard**, not `auth:sanctum`. Per request it:
   1. finds the token by its hash and rejects it if expired;
   2. sets the tenant from `device_tenant_id` through `TenantContext`, then clears it when the request ends;
   3. loads the device under row-level security and requires `active`;
   4. checks the route's ability;
   5. updates `last_seen_at` only when it is more than 5 minutes old. Sanctum's per-request `last_used_at` write is not used.

   Sanctum's cookie-based SPA authentication is not enabled.
5. **Housekeeping.** A daily scheduled task deletes expired tokens (`sanctum:prune-expired`) and sign-up codes that expired more than 24 hours ago. Neither table is a never-delete table.

### 5. Revocation

- Revoking needs `devices.manage` at the device's branch and a reason.
- One transaction sets `revoked` and deletes every token of that device, with an audit entry. The device's next request gets 401, and every challenge after that gets 403 `revoked`.
- A revoked device can't be re-approved. It signs up again with a new key.

### 6. The Devices page

- Shown behind `tenant` and then `can:devices.manage`.
- The list is filtered to branches where the user holds `devices.manage`; a check with no model only means "held somewhere".
- Contents:
  - counters by branch: add, rename, archive;
  - for each counter, a "Create sign-up code" action that shows the code once;
  - devices with name, counter, status, last seen (relative, with the exact time on hover), app version, who approved it, and the key code (not for a waiting device);
  - actions approve, reject and revoke, each asking for a reason.
- Every string is translated, and everything works from the keyboard (ADR 0019).

### 7. How this works offline at the counter (Phase 2 contract)

- **Sign-up and approval need the internet.** Nothing else in this ADR does.
- **The private key never leaves the device.**
  - The counter keeps it in Windows CNG, on the TPM when the PC has one.
  - The PWA keeps it as a non-extractable WebCrypto key.
  - The server never sees it, and there is no backup: a lost key means a new sign-up.
- **Outbox batches will be signed with the same key.** The message starts with `local-pos/sync-batch/v1` and carries a per-device sequence number. The server can then reject a forged or altered batch, and spot a gap.
- **Offline lease.** The counter stops starting new bills when `offline_until` passes without contact with the server. Each token response moves the lease 7 days ahead. The counter phase decides whether the lease must also be signed by a server key.
- **Revoked while offline.** The counter can't know about the revoke until it reconnects. The cutoff is decided by the server's records, not by the device clock:
  - batches up to the last sequence number the server acknowledged before `revoked_at` are processed normally;
  - later batches go to a **quarantine for the Admin to accept or reject**. Real money was taken, so nothing is silently dropped.
  - The sequence column and the quarantine come with the sync design. This ADR fixes the rule.
- **The counter's clock is never trusted** for security decisions; only the server's time and the sequence numbers are.

### 8. API contract (version 1)

| Method and path | Access | Purpose |
| --- | --- | --- |
| `POST /api/v1/devices/enrol` | Public; rate-limited per IP | Code, public key, device ID, name, version → tenant ID, device ID, fingerprint, `pending` |
| `POST /api/v1/devices/challenge` | Public; rate-limited per device and IP | Tenant ID, device ID → nonce, expiry |
| `POST /api/v1/devices/token` | Public; rate-limited per device and IP | Tenant ID, device ID, nonce, signature → token, `expires_at`, `offline_until` |
| `GET /api/v1/device` | `device` guard, ability `device` | The device, its counter and branch, `offline_until`. Also serves as a heartbeat |

- The three public routes go into `RouteAccess` with their reasons, and the fourth is checked by `RouteAuthorizationTest`.
- A wrong code, an unknown device and a bad signature all return the same 422 message, so a probe learns nothing.
- Failures are logged without codes, nonces or signatures.

## Consequences

- **New package:** `laravel/sanctum ^4.5.0`, named in TDR-9. It supports Laravel 13. It is pinned through `composer.lock` like the rest.
- Two new platform tables, `device_enrolments` and `personal_access_tokens`. They hold hashes and tenant IDs, no secrets, and get the platform-table guards.
- A copied token works for at most an hour, and a new one can't be made without the device's key. A stolen PC still holds a working key until the Admin revokes it. This is why revoke takes one click and the page shows when each device was last seen.
- If the key is software-only (no TPM), malware on that PC could use it but not copy it out. The counter phase may show the key's protection level; it is reported by the device and so is only informative.
- Device identity proven by a signature is also what the later PIN sign-in (ADR 0023) and the signed outbox build on.
- `CLAUDE.md`, `docs/security/asvs-l2.md` (V2, V3), `PrivilegeGuard`, `TableGuards::NEVER_DELETE`, `RouteAccess`, the CHANGELOG and the Hindi are updated in the same PR.

## Amendment (2026-12-03): sign-up codes only through owner functions

**Why `device_enrolments` is a platform table (confirmed).** A device presents its code before anyone knows its tenant, so the lookup can't run under row-level security. With table rights, though, the runtime user could list every business's codes. Their hashes cover only about 40 bits, so they could be brute-forced offline in minutes. A device signed up that way would still need the business's Admin to approve it by typing the key code shown on the PC, but listing codes is still more than the runtime user needs.

**Decision:**

1. **Two owner-owned SECURITY DEFINER functions** with a pinned `search_path` and schema-qualified names, executable only by the runtime user. They are listed in `PrivilegeGuard::REQUIRED_FUNCTIONS`.
   - `platform_device_enrolment(code_hash)` returns the one usable code with that hash (unused and not expired) and nothing else.
   - `platform_claim_device_enrolment(id, device_id)` uses the code up once. It runs in the same transaction as the new device row, so of two devices sending the same code, the second waits on the row lock, gets `false` and rolls back.
2. **The runtime user loses SELECT, UPDATE and DELETE** on `device_enrolments` and keeps INSERT to create codes. This is the contract step, shipped with PR-09b: the release before this amendment still reads, updates and deletes the table directly (expand/contract, CLAUDE.md).
3. **Keep used and expired codes** for the record, instead of pruning them. The table joins `TableGuards::NEVER_DELETE` (`guard_delete`) in the contract step, and `devices:prune` now deletes only expired tokens. The rows are small: one per sign-up code.
4. **Codes are hashed with HMAC-SHA256 under the application key**, not plain SHA-256, so a copy of the database alone isn't enough to try all codes. Codes created in the 15 minutes before the deploy stop working; the Admin creates a new one.
5. **Attempts.** Codes stay single-use and last 15 minutes. Sign-up attempts are limited:
   - 10 a minute and 50 an hour per IP, as before;
   - now also 300 an hour across all addresses.

   A per-device limit means nothing at sign-up, because the device ID in the request is chosen by the caller. Challenge and token requests keep their per-device limit.

**Consequences.**
- **Grant drift:** while cPanel's re-grant is in effect, the runtime user could read the table again, for up to 5 minutes until `db:privileges:check --repair` revokes it. This is the same window as for every table (ADR 0021). The HMAC keeps the hashes useless without the application key.
- **Tests:** tests that read `device_enrolments` directly move to the functions in the contract step.

## Amendment (2026-12-22): one device per counter, and the handover (ADR 0037)

A counter's device numbers its bills offline (ADR 0037), so two PCs on one counter would print the same numbers.

- **One approved device per counter.** Approving a device is refused while its counter has another approved device. The counter's row is locked, so two approvals can't both pass. This replaces §2's "the old one is revoked" as the way to swap: the old one must be revoked first.
- **The handover.** Before a replacement is approved, an Admin records the last invoice and credit note numbers the revoked PC printed, from its receipts, or confirms nothing is missing.
  - It needs the new permission `devices.handover`, which only the Admin role may hold (`permissions.admin_only`).
  - It is audited as `device.handed_over`.
  - The Devices page lists revoked PCs that wait for it, with the form for those who may record it.
  - The new device starts after those numbers. If the old device syncs later, its bills up to them fill gaps, and those above them go to the quarantine.
- **§7, revoked while offline:** this fixes what happens to a revoked device's numbers. How its batches are accepted still comes with the sync design (S7).

## Amendment (2026-12-22): the `sync` ability (ADR 0038)

- §4 said `sync` would come with the counter phase. It comes now, with the pull (`GET /api/v1/sync/pull`, ADR 0038): `DeviceAbility::SYNC`, given to counter tokens.
- Tokens issued before this gain it at their next hourly refresh, as `pin-login` did.

## Amendment (2026-12-22): signed batches and the revoked path (ADR 0039)

- §7's signed batches are built: the signature covers `local-pos/sync-batch/v1`, a newline, then the whole body (tenant, device, every sequence number and every entry's content), so a batch can't be replayed under another device or altered.
- §7, revoked while offline: a revoked device pushes to `POST /api/v1/sync/push` without a token, proven only by its batch signature against its stored key. Only a device approved once and revoked within the last 90 days is heard; anything else gets the same refusal. Everything new it sends goes to the quarantine for an Admin to accept or reject (ADR 0039 §4–5). Entries the server acknowledged before the revoke stay as they were.
- A device that resends a sequence number with other content (a forged batch, or a PC restored from a backup) is marked as needing attention on the Devices page. Recovery is revoke and hand over.

## Amendment (2026-12-28): the counter app's device, as built (A2-1)

The counter app (ADR 0047) now signs up, waits for approval, takes tokens and pulls. What it does, where §3–§7 left it open:

- **The key.** ECDSA P-256, made at sign-up and never exported: in the TPM through the Microsoft Platform Crypto Provider where it can be made and used there, else in the Software Key Storage Provider with export turned off (`store/win.rs`). The app reports which as `key_protection`. Each sign-up gets a new key, named with the device's ID, so an earlier key is never replaced.
- **Software keys are weaker, and the approval card says so.** "Non-exportable" in the software store is a flag, not a wall: someone who can run code as that Windows user, or an administrator, can copy the key and act as the device until it is revoked. The Devices page's pending card warns "Key kept in software (no TPM)" and asks the approver to approve only a PC they trust. A later setting could let a business refuse non-TPM counters at approval; not built now.
- **Approval** is awaited by asking for a token every 15 seconds; the challenge limit (10 a minute per device) allows it.
- **Tokens** stay in memory and are replaced after 50 minutes. A 401 drops the token, and the next challenge says why.
- **The lease** comes from `offline_until` in each token and each `GET /device`. It fails closed when the PC's clock is more than 5 minutes behind the latest time the device has seen: its own clock or the server's (the lease's time less 7 days).
- **Pulls** run every 5 minutes, and at once after approval, page after page until the server has no more. Failures back off from 30 seconds to 5 minutes.
- **Revoked or rejected** (403 at the next challenge): everything pulled is wiped in one transaction, before anything else: the synced tables, cashiers, settings, the name search and the pull's cursor. The database, its escrow blobs and the device's key and record stay, so a revoked device can still send its last batches (§7, from A6). A new sign-up moves the old record to a retired list, keeping its key's name.
- **An inactive business** (403 `tenant_inactive`) keeps its data: it may come back.
- **The HTTP client** is `reqwest` 0.13.5 with the features `tauri-plugin-updater` already builds (native-tls through Windows' schannel, the system proxy, JSON; no rustls), so `Cargo.lock` gains no crate (Nitin, 27 Dec 2026). HTTPS only, Windows' certificate checks, 10 seconds to connect, 30 between reads, a minute a request.
