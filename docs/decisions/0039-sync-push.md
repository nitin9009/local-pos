# 0039. Sync API: what a counter pushes

- Status: Accepted, amended 2026-12-22 (§11 where a counter resends from, §12 reports) and 2026-12-29 (§13 reprints and discarded held bills)
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md §8 (offline counter and synchronisation, steps 2 and 3: `POST /sync/push`), security table; ADRs 0015 (audit log), 0021 (privilege drift and table guards), 0022 (devices, §7 offline), 0023 (cashier PINs, §6 offline), 0029 (parties), 0037 (device-issued numbers), 0038 (sync pull); the Phase 2 plan, S7

## Context

A counter bills offline and keeps every bill, PIN event and new customer in an outbox. Step 2 of §8 sends the outbox to `POST /sync/push` in batches, each entry with its UUID as the idempotency key. Step 3 says: "The server posts each bill through the Posting Service and returns an acknowledgement; the counter marks the entry as synced."

Posting a sales bill needs S3 (sales accounting, waiting for the CA's answers) and S4 (stock out). Without the push, though, nothing the counters print reaches the server: no numbers for the gap report, no PIN events for the audit log, and no way to test the outbox against a real server. A printed bill also has to reach the server even when it can't be posted: the money was taken and the receipt handed over.

So S7 is split in two:

- **S7a (this ADR):** the push itself. Bills are stored as received and numbered on receipt; posting sits behind an interface that does nothing yet.
- **S7b:** S3 fills that interface in, posts the bills waiting, and adds stock out with S4.

## Decision

### 1. Deviation from architecture §8 step 3: stored and numbered on receipt, posted behind `BillPoster`

- The acknowledgement means **"stored and numbered"**, not "posted". When a bill arrives, in one transaction the server:
  1. stores the entry exactly as received (`sync_entries`);
  2. records its number with `DocumentNumbering::record()` (ADR 0037), inside the transaction that saves the received bill;
  3. saves the bill's row (`device_bills`): device, counter, company, type, number, date and the number's row;
  4. hands it to `App\Sync\Push\BillPoster`, in a savepoint.
- `BillPoster::post(DeviceBill): BillPosting` answers `posted`, `waiting` or `held`. Until S3, the binding is `WaitingBillPoster`, which answers `waiting`.
- S3 replaces the binding. `sync:post-waiting {tenant?}` then posts the bills waiting, 100 at a time, each in its own transaction. Posting goes through the Posting Service, as everywhere else.
- Under S3, **a bill the posting refuses is held for review with an Admin notice, never refused**: the counter has printed it.
- The counter can't tell "waiting to post" from "posted", and doesn't need to: both mean the server has the bill. The Devices page shows how many bills wait to post.

### 2. The batch and its signature

- Body (JSON, version 1): `{v: 1, tenant_id, device_id, outbox?: {count, oldest_at}, entries: [{id, seq, kind, at?, data}]}`.
- Header `X-Batch-Signature`: ECDSA P-256 over `"local-pos/sync-batch/v1\n"` followed by the raw body, with the device's key (ADR 0022 §7), as raw r‖s in base64url.
  - The signature covers the tenant, the device, every sequence number and every entry's full content: a batch can be neither replayed under another device nor altered.
  - It is checked against the stored public key **before** the body is parsed, on both paths. An unproven batch gets `DeviceRefused::batch()` (422 `invalid`), whatever the cause.
- An entry's content is compared by the SHA-256 of its canonical JSON (keys sorted, lists kept in order), so a resend with keys in another order is the same entry.
- A batch carries 1 to 200 entries (`sync.push_max_entries`), with contiguous sequence numbers and distinct IDs. The body is capped at 1 MiB (`sync.push_max_bytes`, 413 above it), checked before anything else.
- Rate limit `sync-push`: 60 a minute per IP and 30 a minute per device named in the body.
- The server never logs the body or the signature. It stores the batch as received (`sync_batches`, with its signature) as evidence.

### 3. The sequence

- Each entry has its own sequence number, contiguous per device. `devices.sync_last_seq` is the highest received.
- **An entry resent unchanged** (same ID, sequence number and content) gets the same answer, and nothing is stored twice.
- **A conflict** (a sequence number already received with other content, or an ID already received under another sequence number) refuses the whole batch with 409 `sequence_conflict`. The causes are a forged batch or **a PC restored from a backup**, which numbers again from where the backup was taken. The first time:
  - the device is marked as needing attention (`devices.attention_reason = sequence_conflict`);
  - it is audited as `device.sequence_conflict`, with the device as actor;
  - the Admins get a security notice (`sync.sequence_conflict`).

  The Devices page shows "Needs attention" with the reason. Later conflicting batches are refused without new notices.
- **Recovery is revoke and hand over** (ADR 0037 §5). The device then pushes on the revoked path (§4), and its unaccepted entries go to the quarantine. Entries that conflict are held as `sequence_conflict`, beside the originals.
- **A jump** (the first new entry is more than one after the last) is accepted. It is audited as `device.sequence_jumped` with the number skipped, and the Admins get a notice. Skipped entries are accepted if they arrive later.
- Each new entry is applied in its own transaction, with the device's row locked, so two pushes from one device take turns. The answer: `{accepted_through, results: [{id, seq, result: stored|held, reason}], server_time}` (`accepted_through`: §11).

### 4. A revoked device's last batches

A revoked device has no token. It pushes to the same endpoint without one, proven only by its batch signature (ADR 0022 §7). The batch is accepted only when:

- its business is active;
- the device was approved once, and was revoked within the last 90 days (`SyncPush::REVOKED_DAYS`);
- the signature verifies against its stored key.

Anything else gets the same `DeviceRefused::batch()` answer. Everything new it sends is held (`device_revoked`). Held entries count as received for `accepted_through` (§11). Resending an entry it was held under, changed or under another ID, refuses the batch (409).

### 5. The quarantine: held, never refused

What can't be applied is **held in the quarantine** (`sync_held_entries`), stored as received with its reason. The entry is acknowledged, so the outbox drains. A printed bill is never lost.

| Reason | When |
| --- | --- |
| `device_revoked` | Sent by a revoked device (§4). |
| `sequence_conflict` | A revoked device's entry that reuses a sequence number already received (§3). |
| `number_refused` | `record()` refused the number: the wrong financial year, outside the counter's series, or not matching its prefix. **The whole bill** is held, with the reason. |
| `number_quarantined` | `record()` put the number in its quarantine (`number_taken`, `after_handover`); the bill is held with it. |
| `invalid_entry` | Data that can't be read, or a bill from a device with no counter. |
| `unknown_kind` | A kind this server doesn't know yet. |
| `duplicate_bill` | A bill (by its UUID) already received in another entry. |
| `customer_refused` | A customer `PartyService` refuses (§7). |

- The Admins get one notice a batch (`sync.held`) with the count, except for `number_quarantined`, which `record()` has noticed already.
- The Devices page lists the quarantine, oldest first (100 shown), without the stored payload.
- **Accept** (`devices.held.accept`) records a held bill under the number it printed or a corrected one, through `DocumentNumbering::recordCorrected()`, and stores it to post. The corrected number must be in the counter's device series for the bill's year, and free:
  - for a device that was handed over, at or below the cutoff;
  - for a device still approved, a missing number (at or below the series' last), because the device will print the next ones itself;
  - for a revoked device without a handover, any free number (the series moves forward).
- **Reject** (`devices.held.reject`) needs a reason. A rejected bill's number is marked **cancelled** (`document_number_gaps`, reason `cancelled`, with who and why), for GSTR-1 Table 13.
- Both need `devices.handover` (Admin only), are audited (`sync.held_accepted`, `sync.held_rejected`), and are decided once (`sync_held_decisions`, unique per held entry).

### 6. Entry kinds

- **`sales_invoice` and `credit_note`**: §1. `data` holds the bill's UUID, its number, prefix and running number, its date, and the rest for the poster.
- **`pin_event`**: a failed PIN, an offline lockout, or an offline session started or ended (ADR 0023 §6). Audited with the device as actor (`cashier.pin_failed_offline`, `cashier.pin_locked_offline`, `counter_session.started_offline`, `counter_session.ended_offline`). The entry carries the membership, the session if any, and **both the device's time and the server's receipt time**. Never a PIN.
- **`customer`**: §7.
- **`bill_reprinted`** and **`bill_discarded`**: §13.

### 7. Customers a counter creates

- The counter's UUID for the customer is the idempotency key (`counter_customer_links`).
- **A GSTIN already on file**: the existing party is used, and the counter's UUID is mapped to it.
- **The same phone only**: the customer is created, and flagged as a possible duplicate of the other party with a notice (`parties.possible_duplicate`). The bill is not blocked.
- **Otherwise** it is created through `PartyService::createForCounter()`, with the device as actor. A credit limit isn't checked, because there is no user.
- **A customer `PartyService` refuses** is held as `customer_refused`. Under S3, a B2C bill naming it posts without a customer; a B2B bill is held.

### 8. The outbox report

- The counter reports its outbox count and the time of its oldest unsynced bill with each push (`outbox`) and each pull (`outbox_count`, `outbox_oldest_at`).
- The Devices page shows, for each counter device ever approved: last pull, last push, both reported values, bills waiting to post, and entries held.
- It warns when the oldest bill has waited **more than an hour**, and more strongly after **a day**. The warnings are worked out on the server from the server's clock.

### 9. Tables (expand-only, PostgreSQL 10)

- New tenant tables, all insert-only for the runtime user (SELECT and INSERT; `guard_update` and `guard_delete`): `sync_batches`, `sync_entries` (unique per device and sequence), `sync_held_entries` (unique per device and entry ID), `sync_held_decisions`, `device_bills` (from exactly one received or held entry), and `counter_customer_links`.
- `devices` gains `sync_last_seq`, `sync_last_push_at`, `sync_last_pull_at`, `outbox_count`, `outbox_oldest_at`, `outbox_reported_at`, `attention_reason` and `attention_at`, all nullable.
- `document_number_gaps.reason` also allows `cancelled` and `lost_with_device`.

### 10. API (version 1)

| Endpoint | Guard | Answers |
| --- | --- | --- |
| `POST /api/v1/sync/push` | `throttle:sync-push`, `device.push` | 200 results; 401 a revoked token; 409 `sequence_conflict`; 413 too large; 422 `malformed` or `invalid` |

`device.push` (`AuthenticatePush`): with a bearer token it is `device:sync`; without one it marks the request for the revoked path (§4). It is in `RouteAccess::AUTHORIZING_MIDDLEWARE`, because the device's key, not a user permission, authorises it.

### 11. Where a counter resends from (amendment of 22 Dec 2026)

A restored server database loses what counters pushed after the restore point, though the counters marked it as sent. An entry can also go missing on the way (a jump, §3). So the server says, and the counter acts on it:

- **Every push and pull answer carries `accepted_through`**: the highest sequence number up to which the server has **every** entry of the device, received or held. It is in a push's 200 answer and in its 409 and 422 refusals once the device has proved its key, and on every page of a pull, including `{"full_resync": true}`.
- It is contiguous, not the highest number received: after a jump from 1 to 5 it stays at 1 until 2–4 arrive. A highest-received number would hide the gap.
- It is kept on the device (`devices.sync_accepted_through`) and only ever walked forward over the entries, with the device's row locked. An empty or stale value is only ever too low, and the walk corrects it, so it needs no backfill.
- **The counter's requirement (A6):** whenever `accepted_through` is below the last sequence number it has sent, it resends automatically from the next one. Resending what the server already has gets the same answers and stores nothing twice (§3). The counter keeps sent entries for **at least 30 days**, which returns need anyway.
- Until A6 ships, the restore steps in the deploy runbook (§5) stay.

### 12. Reports show what they don't include yet (amendment of 22 Dec 2026)

- Until S3 posts them, counter bills aren't in the books. The trial balance shows "N counter bills received, not yet posted" whenever any exist for the company, and the bills held for review, with a link to the Devices page for those who may see it (`PendingCounterBills`, the `CounterBillsNotice` component).
- Every report on the books added later (day reports, ledgers by day, the sales register) shows the same notice. It links to the list of waiting bills once that list exists.

### 13. Reprints and discarded held bills (amendment of 29 Dec 2026, A6-0)

The counter app records two things about its bills besides the bills themselves: each reprint (ADR 0047 §14) and each held bill a cashier discards (ADR 0047 §12). A6 sends them; the server receives them through `App\Sync\Push\CounterBillEvents`:

- **`bill_reprinted`**: `bill_id` (the bill's UUID), `format` (`receipt`, `A4` or `A5`), `print_number` (2 or more: the first print is the original), `printer` (Windows' name for it, up to 255 characters, or null for an A4 or A5 copy printed through the dialog), `nothing_came_out` (whether the cashier said nothing came out of the last one) and `membership_id` (who reprinted it). Audited as `counter_bill.reprinted`.
- **`bill_discarded`**: `held_bill_id` (the held bill's UUID), `line_count`, `total_paise` (or null when the held bill had no total yet) and `membership_id` (who discarded it). Never its lines or its customer. Audited as `counter_bill.held_discarded`.
- **`credit_note_reprinted`** (A7-1c, 30 Dec 2026): a credit note's reprint at the counter app (ADR 0047 §18), read as `bill_reprinted` is but naming the note by `credit_note_id` (its UUID). Audited as `counter_credit_note.reprinted`.
- Both are stored as received (`sync_entries`) and audited like PIN events: the device as actor, the cashier's membership as subject, the counter's own time and the time received. Either needs the counter's time. One that can't be read is held as `invalid_entry`, never refused.
- For now they are only audited (Nitin, 29 Dec 2026). Showing a counter bill's print count on its bill page is for later.

## Consequences

- Counters can push from now on. Numbers, gaps, PIN events and customers reach the server before S3, and the outbox can be tested end to end.
- The books don't show counter sales until S3 ships and `sync:post-waiting` has run. Until then, sales reports must not count `device_bills`.
- `WaitingBillPoster` is replaced by S3's poster. S3 adds a record of postings, which narrows "waiting to post" (now every `device_bills` row).
- A restored PC is caught on its first push. The cost is that a restored PC can't push again until it is replaced.
- A restored **server** database loses what counters pushed after the restore point, which the counters have marked as sent. Each counter resends it, from `accepted_through` (§11), once A6 ships; until then the deploy runbook (§5) lists what to check.
- Later:
  - a page for the gap report and the cancelled numbers (with W2);
  - linking a held customer to an existing party (S7a can only reject it);
  - S8's alert for a cashier locked out offline (`cashier.pin_locked_offline` is already audited);
  - S7b: posting, stock out and the B2C/B2B rule for held customers.
