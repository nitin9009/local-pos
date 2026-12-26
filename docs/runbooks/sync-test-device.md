# The staging test device (ADR 0044 §9)

There is no counter app yet, so counter bills are tested on staging with a test device run from the server: `php artisan sync:test-device`. It enrols through the real device API, signs every batch with its own P-256 key, and pushes bills, credit notes, exchanges and shifts built from scenario files in `server/resources/sync-scenarios/`.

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

`--cashier` names the member of the business the bills say billed them: the bills list shows that member under the counter. Each bill is numbered next in the counter's series, priced at the item's price and taxed at the rate in force on its date, unless the scenario says the counter printed otherwise. The command prints the server's answer, including `accepted_through`. Then it prints one line per document, with its number and what became of it, for example `Credit note DEV1/R2627/0010: stored, held (Returns more than is left)`. The other outcomes are `stored, posted`, `stored, waiting to post`, and `held for review (<reason>)` for an entry in the quarantine. An exchange line also names its new bill.

| Scenario | What it pushes | What to check |
| --- | --- | --- |
| `plain-bills` | A shirt for cash, 2 kg of dal by UPI, a shirt and dal by card, 5 kg of dal on credit to QA Traders, a new GST-registered customer from Maharashtra, and a shirt to them by UPI (IGST). Needs `--var qa_traders_gstin=<QA Traders' GSTIN>` | All five posted. Bills list, stock, QA Traders' ledger, the new customer |
| `figures-differ` | A shirt printed at 12% (its rate is 5%), and dal whose printed total is ₹1 more than its line | The shirt posted as printed, flagged "Figures differ from the server's". The dal held as "figures don't add up", with an Admin notice. Accept it (the ₹1 goes to Round-off) or reject it on the Devices page |
| `locked-day` | Dal dated 1 Dec 2026 | With the books locked through 1 Dec (Financial years page), it posts on the first open day, reported late, with a notice. Without the lock it posts on 1 Dec |
| `jump` | Two dal bills, the first held back on the device | The second posts. `accepted_through` stays below it |
| `fill` | Sends what `jump` (or `waiting-return`) held back | It posts, and `accepted_through` catches up |
| `returns` | The shirt of `DEV1/2627/00001` back for cash; 1 kg of dal back against a web bill of supply; an exchange, the shirt of `DEV1/2627/00002` for 5 kg of dal with ₹99 back in cash; and the shirt of `DEV1/2627/00001` again, as if the counter had missed the first return. Needs `--var web_bill=<the web bill's number>` | The first three post (the exchange as a note and a new bill). The fourth is held as "Returns more than is left", with Reject only. In the credit notes list, the second note (against the web bill of supply, `DEV1/R2627/0002` on a fresh counter) reads "Against a bill of supply". It does not read "No GST to reduce", which is only for a note on a tax invoice with nothing taxable on it |
| `held-returns` | Dal printed ₹1 over its line, and a note returning it | The bill held as "figures don't add up", the note as "Its bill is held". Accept on the note is refused. Reject the bill, and the note then shows "Its bill was rejected", with Reject only. Reject it too |
| `rejected-return` | Another note against that rejected bill | Held at once as "Its bill was rejected" |
| `waiting-return` | Dal held back on the device, and a note returning it | The note waits (Devices: waiting 1). Push `fill`: the bill posts, then the note |
| `over-return` | One credit note returning 1 of line 1 of any bill, as a counter that knew of no earlier return would print it (it was offline, or another counter already took the return). Needs `--var bill=<the bill's number>` | With less than that left on the bill, held as "Returns more than is left": the reason says "… but none of it is left on the bill." (or how much is left), and only Reject is offered |
| `after-cutoff` | For the cutoff company (§6): a shirt sold on 20 Mar 2026, returned today, printed as reducing GST | The note posts without GST, flagged "Figures differ" and GST not reduced |
| `shift` | A shift (S7b-3a): opened with a ₹2,000 float, the shirt for cash, 2 kg of dal by UPI, ₹500 to the safe, ₹200 change from the safe and its correction, a cleared bill of ₹150, and a close counted ₹10 short | Both bills post with the shift. The close settles at once and, at the default tolerance (₹0), waits for approval on the Shifts page. Approving it posts ₹10 to Cash short or over |
| `shift-waiting` | A shift with a ₹1,000 float, dal printed ₹1 over its line (held), and a close counted exactly | The close shows "Waiting for 1 bill" on the Shifts page and the device's card. Its X/Z report is provisional. Decide the bill on the Devices page: the close then settles, flagged "Expected figures differ from the counter’s" if the bill was rejected |
| `shift-pay` | Pay-outs (S7b-3b), for a company not owned by directors: a ₹2,000 float, the shirt for cash and 1 kg of dal by UPI, a ₹300 petty expense to Printing and stationery, petty expenses of ₹400, ₹150 and ₹50 to Rent, the owner's ₹500 out and ₹25,000 in, and a close counted exactly (₹26,399 cash, ₹140 UPI) | Both bills post with the shift. Each pay-out posts by the device in the `CP` or `CR` series, flagged `without_right` for a Cashier. The three to Rent are held unless Rent is one of the company's petty expense accounts: decide one each way on the Devices page (as recorded, another account, Cash short or over). Drawings and capital get no warnings |
| `shift-directors` | A director's cash (S7b-3b, per director from S7b-3c), for a company whose constitution is a private, one person or public limited company, and a director in use with nothing yet on their loan account, named by `--var director=<name>`: a ₹2,000 float, ₹25,000 in, ₹500 out, ₹20,000 out, ₹6,000 out, ₹100 out naming no director, and a close counted exactly (₹400) | The first four post to that director's own loan account. The ₹25,000 in is flagged `cash_loan_limit` (s.269SS or s.185, by the day), the ₹500 and ₹20,000 out `cash_repayment_limit` (₹25,000 and ₹24,500 owed), the ₹6,000 out only `director_loan_debit` (₹4,500 owed, so ₹1,500 in debit). The ₹100 out is held as `director_not_named`, for an Admin to choose the director on the Devices page |

The test device works each return out as the counter app would. By default it refuses a return of more than is left of the bill, as the app does when it knows of every earlier return. A real counter can still send one, which is why the server holds it. `"stale": true` on a return makes the test device work it out as if nothing had come back yet. That is how `over-return`, and the fourth note of `returns`, reach the server. It still can't return more than the bill sold. The note is signed and numbered next in the counter's series, like any other. To send one against a bill that has already been returned in full (for example `WEB1/B2627/0002`):

```bash
/usr/local/bin/php artisan sync:test-device push <device ID> over-return --cashier=<cashier's email> --var bill=WEB1/B2627/0002
```

`returns` is meant for a fresh counter. Its first three notes return what a fresh counter's first bills sold, so after a first run they are refused on the device and nothing is sent. Use `over-return` to test the hold again.

A return names its bill by number (`{"number": …}`, a web bill or a counter's, posted or not), or by the `ref` a scenario gave it, in this run or an earlier one (the device's state keeps refs). Its figures are worked out as the counter app does, from the bill's own tax and earlier returns. `"stale": true` ignores earlier returns, and `"print_gst_reduced"` sets what the note printed.

Shift entries (`shift_open`, `shift_handover`, `cash_move`, `bill_cleared`, `shift_close`) need `--cashier`. The test device keeps the open shift in its state between runs: the bills and notes it sends while a shift is open carry the shift, and the close counts what the counter app would expect (the float, plus what bills took in each mode, less refunds, plus change from the safe, less cash to it). `count_off_paise` on the close (or a handover) makes the count short or over; `expected_off_paise` makes the device's own expected cash wrong. A handover names the next cashier by email (`"to"`). Each shift entry prints a line with what became of it, for example `Shift close (counted ₹2,289.00, the device expected ₹2,299.00): stored, settled; waits for approval`. A close that waits prints `stored, waiting for N bills or notes`. A pay-out prints its voucher and flags, for example `Cash move petty_expense ₹300.00: stored, posted as CP/26-27/00001 (without_right)`, or `stored, held for an Admin (account_not_chosen)`. A petty expense names its account by name (`"account": "Printing and stationery"`), or by `account_id` to test one the server doesn't know.

`--replay` sends the last batch again, byte for byte:

```bash
/usr/local/bin/php artisan sync:test-device push <device ID> --replay
```

Nothing new is stored or posted, and the answer is the same.

### Key escrow (ADR 0047 §7)

```bash
/usr/local/bin/php artisan sync:test-device escrow <device ID> [--db-key=1]
```

It pulls once, and prints which escrow key the pull names and how many of the device's database keys the server holds on it. Then it sends a key escrow for test database key number `--db-key` (default 1), and prints the server's answer.

- With a key in place, the first send answers `201`, `"status": "stored"`.
- Sending the same number again answers `200`, `"status": "already_held"`, and the server keeps the first blob.
- A new number is a new database key: `201` again, and a second row.
- Before any key is in place, the answer is `409`, `"status": "no_escrow_key"`.

The blob is 512 random bytes, not a real wrap, so nothing can be restored from it. `php artisan escrow:status` lists the device and how many keys are held for it (runbook `counter-key-escrow.md` §1).

## 4. Revoke and hand over

To test a replacement, or to test again after a device was forgotten:

1. Revoke the device on the Devices page (if it isn't already).
2. Record its last numbers through **Hand over** (Admin only): the last invoice, bill of supply and credit note it printed. Leave a type blank, and tick that nothing is missing, if it printed none of that type. While last financial year is open, the form asks for that year's numbers too: enter there the last number the PC printed before 1 April (one per type and year).
3. Create a new sign-up code for the same counter, enrol a new test device with it (§2), and approve it.

The new device numbers on from the old one's last numbers, in the same series.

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

## 6. A company for the cutoff test

A credit note reduces GST only until 30 November after its bill's financial year (or the annual return, if filed earlier). Today's staging books began after that day for their oldest year, and the day the books begin is fixed once anything is posted. So the cutoff is tested on a second company, set up once:

1. **Companies and branches** page: add "QA Cutoff Co" with the test GSTIN `27AAACQ9999Q1Z3` (Maharashtra, from the GSTIN), its books beginning on **1 Apr 2025**.
2. **Financial years:** check that the company's books begin on 1 Apr 2025, and that years 2025-26 and 2026-27 are open. If not, set the day there, before anything is posted.
3. **Branch and counter:** add a branch on the Companies and branches page, then a device counter at it on the Devices page, with code **`DEV2`**.
4. **Tax rate:** the shirt's rate must have a version in force on 20 Mar 2026. If it starts later, extend its history back on the Tax rates page; that changes nothing already billed.
5. **Test device:** enrol a second test device with a sign-up code for `DEV2`, approve it, then push `after-cutoff` to it.

Its bill is numbered in `DEV2`'s 2025-26 series, and its note in the 2026-27 credit note series.
