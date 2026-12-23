# The staging test device (ADR 0044 §9)

There is no counter app yet, so counter bills are tested on staging with a test device run from the server: `php artisan sync:test-device`. It enrols through the real device API, signs every batch with its own P-256 key, and pushes bills built from scenario files in `server/resources/sync-scenarios/`.

Staging only, on a test business only (ADR 0001). The command refuses to run in production, or without `SYNC_TEST_DEVICE=true`.

All commands run in cPanel Terminal:

```bash
cd ~/apps/local-pos/current
```

## 1. Before the first test

1. **Keep the key out of backups.** The key is kept in `~/apps/local-pos/shared/storage/app/sync-test/<device>/`.
   - In cPanel, open **JetBackup → Exclude List** and add `apps/local-pos/shared/storage/app/sync-test`.
   - If your JetBackup has no Exclude List, ask the host to exclude that folder. Until they do, forget the key (§5) as soon as each test session ends, so a backup never holds a live device's key.
   - The release package never carries it: `deploy/package.sh` leaves it out, and CI checks that it does.
2. **Turn the test device on.** Add this line to `~/apps/local-pos/shared/.env`, then run `/usr/local/bin/php artisan config:cache`:

   ```
   SYNC_TEST_DEVICE=true
   ```

3. **Make a device counter** for it. On the Devices page, add a counter of kind *Device* at the test branch (for example code `DEV1`, "Staging test device"), then create a sign-up code for it. Its bills are numbered in that counter's own series.

## 2. Enrol and approve

```bash
/usr/local/bin/php artisan sync:test-device enrol <sign-up code>
```

It prints the new device's ID and the start of its key code. On the Devices page, an Admin approves it by typing the start of that key code, as for a real counter.

Keep the device ID: every later command takes it.

## 3. Push scenarios

```bash
/usr/local/bin/php artisan sync:test-device push <device ID> <scenario> --cashier=<cashier's email> [--var name=value]
```

`--cashier` names the member of the business the bills say billed them: the bills list shows that member under the counter. Each bill is numbered next in the counter's series, priced at the item's price and taxed at the rate in force on its date, unless the scenario says the counter printed otherwise. The command prints the server's answer, including `accepted_through`.

| Scenario | What it pushes | What to check |
| --- | --- | --- |
| `plain-bills` | A shirt for cash, 2 kg of dal by UPI, a shirt and dal by card, 5 kg of dal on credit to QA Traders, a new GST-registered customer from Maharashtra, and a shirt to them by UPI (IGST). Needs `--var qa_traders_gstin=<QA Traders' GSTIN>` | All five posted. Bills list, stock, QA Traders' ledger, the new customer |
| `figures-differ` | A shirt printed at 12% (its rate is 5%), and dal whose printed total is ₹1 more than its line | The shirt posted as printed, flagged "Figures differ from the server's". The dal held as "figures don't add up", with an Admin notice. Accept it (the ₹1 goes to Round-off) or reject it on the Devices page |
| `locked-day` | Dal dated 1 Dec 2026 | With the books locked through 1 Dec (Financial years page), it posts on the first open day, reported late, with a notice. Without the lock it posts on 1 Dec |
| `jump` | Two dal bills, the first held back on the device | The second posts. `accepted_through` stays below it |
| `fill` | Sends what `jump` held back | It posts, and `accepted_through` catches up |

`--replay` sends the last batch again, byte for byte:

```bash
/usr/local/bin/php artisan sync:test-device push <device ID> --replay
```

Nothing new is stored or posted, and the answer is the same.

## 4. Revoke and hand over

To test a replacement:

1. Revoke the device on the Devices page.
2. Record its last numbers through **Hand over** (Admin only).
3. Enrol a new test device with a new code.

A revoked device can still push by its signature for 90 days. Everything it sends goes to the quarantine for an Admin to accept or reject.

## 5. When the test is done

```bash
/usr/local/bin/php artisan sync:test-device forget <device ID>
```

This deletes the key and the device's state. Then:

1. Revoke the device on the Devices page.
2. Remove `SYNC_TEST_DEVICE=true` from `shared/.env`.
3. Run `/usr/local/bin/php artisan config:cache`.

The bills it pushed stay: they are posted documents.
