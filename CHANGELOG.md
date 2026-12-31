# Changelog

All notable changes to this project are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed (after A8-3a's staging)

- **"Finish or clear the open bill first." goes away once the open bill is finished or cleared**, instead of staying on screen until the next shift action (the counter app and the web counter).

### Added (shifts, customers and credit at the counter app, A8-3a: shifts)

- **The counter app opens, takes over and closes shifts** (ADR 0047 §19), offline too, as the web counter does: open with the float in the drawer; take over another cashier's shift with an optional count; close with a count of the cash (by notes and coins if you like) and the UPI and card machines' totals, blind where the business counts blind. After the close it shows what was counted, what was expected and the difference; beyond the counter's tolerance the close waits for approval in the back office, under Shifts.
- **With "Bill only in an open shift" on**, bills, returns and exchanges save only in an open shift held by the cashier signed in; every document saved in a shift carries it to the server, which settles the shift once it has them all.
- **The close lists the bills still held**, with who held them, when, their lines and total, and waits only for the open bill. A bill with lines cleared unsaved in a shift is recorded with its line count and total, never its lines.
- **"Close the shift" sits beside "Take a return"** in the counter app, so the bill and "Take payment" still fit its smallest window. Cash to and from the safe, pay-outs and the X and Z reports come with A8-3b.

### Fixed (A8-3a)

- **A refused payment clears once the payment changes** (another mode, a split or an amount), on both counters, instead of staying on screen until the next save.

### Added (shifts, customers and credit at the counter app, A8-2: credit)

- **The counter app takes credit** (ADR 0047 §19): "Credit (pay later)" for a chosen customer, where the counter takes credit. The payment panel shows what is left of their credit limit, with when their balance was read ("Credit left: ₹99 of ₹1,000 (as of 31 Dec 2026, 1:47 pm)"), and refuses more, offline too; a split with cash, UPI or card works. What is left is the limit, less the balance the last pull brought, less this PC's credit bills the server may not have counted yet. A customer with no limit has no check, as at the web counter; one added on this PC gets credit once the back office sets a limit. The receipt prints "CREDIT (PAY LATER)".
- **Returns and exchanges refund to the customer's account** for the bill's own customer, up to what the bill took on credit.

### Fixed (after A8-1's staging)

- **The customer card shows the customer's phone**, masked as the search shows it, so the cashier can see they chose the right person (the counter app and the web counter).
- **A customer added in the counter app goes to the server at once** when it can, as a saved bill does, instead of waiting for the next round.
- **The counter app's top bar says "Waiting to send to the server."** while it's offline or the server refuses, when only entries other than bills wait (a customer added here, a reprint, an offline sign-in). It said "Sending to the server…" even offline.

### Added (shifts, customers and credit at the counter app, A8-1: customers at billing)

- **The counter app adds customers at billing** (ADR 0047 §19): when a search by phone or GSTIN finds no one, "Add a new customer" takes a name for that phone or GSTIN and chooses the customer at once. They are saved on the PC, found again by the same phone or GSTIN, and sent to the back office with the next push, where they keep the same ID (or join the customer who already has the GSTIN). A GSTIN is checked as the back office checks it, and one already on file is found rather than added twice. A new customer gets no credit until the back office sets a credit limit. The web counter still adds customers only in the back office.
- The server reads the counter app's own sample customer entries and the bills naming them, kept with the tests, with the same checks it runs on what a counter sends.

### Added (shifts, customers and credit at the counter app, A8-0: the server)

- **A counter's pull carries what A8 needs** (ADR 0038 amendment of 31 Dec 2026): what each customer with a credit limit owes at the counter's company, by customer ID, with when it was read, for the app's credit limit (A8-2); each cashier's pay-out rights there (petty expenses, the owner's cash), for the app to offer only those (A8-3b); and the petty expense accounts the drawer may pay. The counter app doesn't use them yet.

### Fixed (after A7-2b's staging)

- **The counter app's saved credit note and saved exchange screens hold still** (ADR 0047 §17): the receipts scroll within the screen, as a saved bill's do, instead of the whole window scrolling (seen with "Print again?" open on DEV1). The layout check now covers both saved screens and their "Print again?" question at every size.
- **A bill paid in full by an exchange's credit note says "Paid in full by"** on its back office page, not "Part paid by".

### Added (exchanges at the counter app, A7-2b: the exchange screen and its printing)

- **The counter app takes exchanges** (ADR 0047 §18): from a return, "Exchange for other items" opens a new bill for the returned bill's customer, and "Settle the exchange" sets the smaller total against the other, refunding or taking the rest. It's the web counter's screen, worked out on the PC, so an exchange of this PC's own bill works offline. Offered only to a cashier who may both bill and accept returns. If the customer hasn't reached this PC yet, the screen says so.
- **Both documents print in one receipt job**: the credit note, a cut, then the new bill, each naming the other ("Set against bill …" on the note, "CREDIT NOTE …" on the bill). The drawer opens when cash moves either way. Each document reprints on its own; the A4 and A5 copies print both.
- **"Printed again."** shows after a receipt reprint of a bill, a note or an exchange, and "Nothing came out" is offered only for receipt prints, not for A4 or A5 copies.

### Fixed (the A5 copy)

- **The A5 copy's "No." header no longer wraps** (#200).

### Added (exchanges at the counter app, A7-2a: saving an exchange)

- **The counter app saves an exchange** (ADR 0047 §18): a return and a new sale to the same customer, saved together, as at the web counter. The smaller of the two totals settles the other; the customer is refunded the rest or pays it, never both, and an even exchange has neither. Both documents are numbered in their own series, or neither is, and go to the server as one entry. It needs the rights to bill and to accept returns. The screen comes in A7-2b.
- **The counter app's return lookup names the bill's customer by ID** (`party_id`, nothing personal), so an exchange of another counter's bill bills the same customer.
- The server reads the counter app's own sample exchange, kept with the tests, with the same checks it runs on what a counter sends.

### Added (returns at the counter app, A7-1c: printing credit notes)

- **The counter app prints credit notes on the receipt printer** (ADR 0047 §18), as it prints bills: once saved, with every Rule 53(1A) particular, and the cash drawer opens when the refund was in cash. If it doesn't print, the screen says why (out of paper, printer off) and that the drawer didn't open, with "Print the credit note" to try again.
- **"Print again" for a credit note** asks first, offers "Nothing came out", and prints "DUPLICATE / REPRINT"; the A4 and A5 copies ask first too once the note has printed. Every print is recorded on the PC, and reprints reach the server, recorded in the audit log (`credit_note_reprinted`, ADR 0039 §13) and named on the Devices page if one is ever held.
- A credit note saved before this version isn't printed by the app; reprint it from the back office.

### Added (returns at the counter app, A7-1b: the return screen)

- **The counter app takes returns** (ADR 0047 §18): "Take a return" (Shift+F12) finds the bill, the cashier enters what comes back, sees the credit note and its refund, refunds by cash, UPI or card, and saves and prints it. The same screen as the web counter, worked out on the PC, so a return of this PC's own bill works offline. A cashier without the right to accept returns isn't offered it.
- The note prints through the print dialog for now; A7-1c prints it on the receipt printer and opens the drawer for a cash refund.

### Fixed (the refund panel, both counters)

- **A refund's red message clears once the amounts change**, instead of staying after the cashier corrected them.
- **A refund mode the bill wasn't paid in says so** ("UPI: the bill wasn’t paid this way"), instead of "UPI: up to ₹0".
- **The return screen holds still with the refund split**: at 1150 × 762 the page scrolled and "Save and print" went out of view. The lines and the refund panel now scroll within the screen.
- **"Find the bill" stays on one line**, and the bill's columns keep their widths when a reason shows under a quantity.
- **A return fits a phone**: below 640 px the bill's "Returned" column is left out ("Left" says what can still come back), and the screen is no wider than the phone.

### Added (returns at the counter app, A7-1a: finding a bill and saving its note)

- **The counter app finds a bill for a return by its number**: one it saved itself, online or not, and another counter's online (ADR 0047 §18). A cashier can type the number as printed, without the counter's code, or just its running number. What this PC's credit notes already took back is counted.
- **The counter app saves a credit note** against it, numbered in the counter's credit note series and sent to the server, within the cashier's return limit, each refund mode within what the bill was paid in, and with GST reduced only up to the s.34(2) cutoff. Refund to the customer's account comes with A8. The screen comes in A7-1b.
- **An offline sign-in at the counter app uses the newer of a cashier's rights**: those the last pull brought, or those of their last online sign-in there.
- **The return checks are one set**, run by the server and the counter app on the same cases (`return-builder.json`).

### Security (a development tool's dependency)

- **`minimatch` 11.0.10 → 11.0.31** in the lockfile (GHSA-p9q2-3w37-w9wr, moderate), with `brace-expansion` 5.1.6 and `@isaacs/nonrecursive-glob-match` 1.1.14, which it needs. Development only: ESLint's dependency, never in the server or the counter app. No new package.

### Added (returns at the counter app, A7-0: the server)

- **The counter's pull now carries each cashier's counter rights and limits** (their return limit included), as a sign-in there would give them, so a counter offline holds a cashier to today's rights (ADR 0038 amendment of 30 Dec 2026). The sign-in list shown before a PIN doesn't carry them.
- **The pulled shop carries the company's annual returns** from last year on, so a return at the counter can tell whether its credit note may reduce GST (CGST s.34(2)).
- **The counter app can find a bill by its number online** (`GET /api/v1/counter/return-bill`), within its company, for a signed-in cashier with the right to accept returns, with each line as it was taxed, what is left to return and what each payment mode may still refund (ADR 0047 §18). The buyer's GSTIN, address and state only when the bill names a GSTIN; never a phone or a cost.

### Changed (clearing the bill right after a scan)

- **Shift+Delete asks to clear the bill from an empty scan box too**, where the keyboard is right after a scan (ADR 0047 §17). Before, it worked only in the list of lines. With text in the box, Shift+Delete still cuts it.

### Fixed (the counter on short screens)

- **The counter's right column scrolls as a whole on a short screen**, instead of squashing "Take a return" to half its height and cutting off "Clear the bill" (#208 on staging, at 1000 × 700).
- The layout checks add 1280 × 650, and fail on any button squashed below its smallest height or anything cut off where nothing scrolls.

### Fixed (the counter between 768 and 1024 px, and "Printed again.")

- **From 768 px the web counter has two columns**, the bill and, beside it, the customer and total. Between 768 and 1023 px the bill ran over the customer and Take a return when a shift's bar was open (#207 on staging).
- **The line's buttons sit right under the lines** on a short bill, instead of at the foot of the screen.
- **No more 1 px scroll bar**: the key strip's keys ran 2 px out of their line.
- **"Printed again." now shows in the counter app** after a reprint. The last bill's strip was rebuilt when its print count went up, and the message was lost.
- The layout checks cover 800 and 1000 px wide with a shift open, check that no part of the screen runs out of its area, and check "Printed again." in the app.

### Fixed (the counter's screen at every size)

- **The web counter fits from a phone to a wide screen** (ADR 0047 §17). From 768 px wide the page holds still. On a phone it scrolls as one column, with **Take payment** pinned to the foot of the screen and nothing on top of anything else.
- **Save and print stays in view** while the payment panel scrolls, and the web counter is no longer 4 px wider than the window.
- **The line's buttons fit on one row** where there is room, and never break a label over two lines.
- **The key strip lists only the keys with no button** (scan, close, Tab), and is hidden on a phone.
- **Closing Setup with Esc puts the keyboard back on Setup**, not at the start of the page.
- **"Print again" says "Printed again."** once the reprint has gone.
- The clear-the-bill question's button now reads "Yes, clear the bill", as screen readers already heard it.
- The counter app's top bar stays one row, in Hindi too. The web counter's header links show only their icons on a phone.
- **Layout checks in a real browser** run in CI at every supported size, in English and Hindi (`npm run test:layout` in `counter/`), with `playwright-core` driving the browser already installed.

### Changed (one screen at the counter, for anyone to use)

- **The counter app and the web counter fit one screen** (ADR 0047 §17): the bill fills the window, only the list of lines scrolls, and the total and **Take payment** stay in view.
- **Every key has a button with the key on it**: quantity, unit or pack, line discount, remove the line, bill discount, payment, hold, recall, clear the bill and take a return. Nobody needs to know the keys; seeing them teaches them.
- **The screen says what to do next**: an empty bill says to scan or type the first item, and Take payment says "Add an item first." until there is one.
- **The counter app has a top bar**: the counter and branch, whether bills have gone and when items last came, the language, the cashier and **Setup**. A yellow strip shows only when something needs doing.
- **Setup** holds this PC's details, the shop's details on the bill, the receipt printer, updates and the item search check.
- **The cashier's menu says how they signed in**: "Signed in online" or "Signed in offline: checked on this PC" (#205), with Change my PIN and Sign out.

### Added (the counter app shows what waits to be sent, A6-2)

- **The counter shows bills waiting to reach the server** (ADR 0047 §16). Nothing for the first hour; then a plain line with how many and since when; and a warning beyond the hours set in “Warn at the counter app when bills haven’t reached the server for”, saying to connect the PC today. Billing always goes on.
- **A PC whose bills can't be sent says so and keeps billing**, when the server already has other entries under its numbers. An Admin revokes it and records its last numbers.
- **A revoked PC shows what it still has to send**, and is signed up again only once that has gone (or 90 days after the revoke, or once the server stops taking it).
- **Bills go within a minute of the network coming back**, instead of up to five.
- **"Items updated" survives a restart**, instead of "Getting items from the server…" on a PC restarted offline.
- An offline PIN sign-in refused before the PIN is checked is logged by its reason, never the PIN.
- The offline test runbook for NFR-1 (`docs/runbooks/counter-offline-test.md`).

### Added (the counter app sends its bills to the server, A6-1)

- **Bills saved at the counter app now reach the server by themselves** (ADR 0047 §15): at once after each save when the network is up, and every few minutes otherwise. The back office gets them as it gets any counter's bills, and posts them as printed.
- **Offline PIN events, discarded held bills and reprints go too**, each once, never a bill's lines or a customer, and only as the device that recorded them: after a revoke and a new sign-up on the same PC, the old device's events never go as the new one. Those recorded before this version go only if made since the PC's current sign-up; older ones stay on the PC.
- **Nothing is lost on the way.** An app closed mid-send sends the same again, and the server stores it once. If the server says it lacks something it had (after a restore), the app sends it again by itself.
- **A PC revoked before its bills went still sends them**, by its own key, for an Admin to accept or reject in the back office.
- The Devices page shows how many bills wait on the PC and since when, from every send and pull.
- Nothing new on the counter's screen yet: the waiting bills and the warning come in A6-2.

### Added (the server, for the counter app's outbox, A6-0)

- **The server now receives a counter app's reprints and discarded held bills** (ADR 0039 §13). Each is audited with the PC as actor and the cashier named: a reprint with its bill, format, print number, printer and whether nothing came out of the last print; a discard with its line count and total, never its lines or customer. One the server can't read is held for review, never refused. The counter app sends them from A6-1.
- **A new setting, "Warn at the counter app when bills haven't reached the server for (hours, 2 to 72)"**, default 24, for the business, a branch or a counter. The counter app receives it on its next pull and shows the warning from A6-2.
- The Devices page names held reprints and discards ("Bill reprinted", "Held bill discarded").

### Fixed (the counter app, after A5-2's staging on DEV1)

- **An A4 or A5 copy from the counter app prints only the copy.** It printed the whole app window around it (three sheets for one A4 copy), with the date, the address and the page count in the corners. Now the rest of the window stays off the paper, and the copy has no page margin, so no browser header or footer prints; its margin is kept inside the copy, on every page. Receipts and the web counter's copies are unchanged.
- **An A5 copy from the counter app no longer prints the date, title, address and page number in its corners.** The app's web view prints on the printer's default paper whatever size the page asks for, so the A5 page sat in the middle of a larger sheet with room for the browser's header and footer. The counter app's copies now set no paper size and fill the paper they print on; for a true A5 copy choose A5 in the print dialog, or make it the printer's default (runbook). The web counter, receipts and the bills pages are unchanged.

### Added (printing bills in the counter app, A5-2)

- **The counter app prints a saved bill's receipt on the PC's receipt printer** (ADR 0047 §14). The bill is saved first, then printed while the screen says "Printing…"; a printer that is off or out of paper never freezes the app or stops a save.
- **A print that fails says why**: off or not connected, out of paper, paper stuck, cover open, or not printed in time. A stuck job is taken off the printer's queue, nothing is counted, and "Print the bill" prints the original again. For a cash bill the screen adds that the drawer didn't open either.
- **The receipt prints every Rule 46 particular**: the counter, the place of supply and "Reverse charge No", the buyer with their GSTIN, address (on file or typed), delivery address and state, each line's HSN, quantity with its unit code, discount and taxable value, cess, exempt, nil-rated and non-GST values, and "For <legal name>" with the signatory. It prints what was saved with the bill, never today's names or prices. Item names in Hindi print as "?" until #195.
- **The drawer opens only on the original of a bill that took cash**, alone or in a split; never on a reprint.
- **Every print is recorded on the PC**, who, when and on which printer, and counted only once the printer has it. "Print again" asks first, as before, and now lets the cashier say "Nothing came out: print again": many receipt printers can't tell the app, so the answer is recorded with the reprint, which is still marked "DUPLICATE / REPRINT".
- **The last bill saved on the PC can be printed again after a restart** ("Last bill on this PC"). Older bills are reprinted from the back office once they reach it (A6).
- **A4 and A5 copies print through the Windows print dialog.** After the first print, a copy asks first and is marked as a copy.
- **Before installing an update, the app says how many saved bills haven't reached the server yet**; they stay saved through the update.

### Fixed (the counter app, after A5-1's staging on DEV1)

- **"Held by … · Recalled by …" no longer stays on screen after a recalled bill is saved.** It showed on the next bill too, until that one was cleared. Only the screen was wrong: the saved bills record who held and recalled them correctly.
- **The UPI note no longer talks of a QR code in the counter app**, which offers none by decision. It says "The customer can pay ₹… to …" instead. The web counter still shows its QR.
- **Choosing a customer in the counter app no longer says "Credit isn't turned on for this counter."** There's no setting to turn on; it says credit comes with a later update of the counter app (A8). The web counter's message is unchanged.

### Added (saving a bill in the counter app, A5-1)

- **A cashier can take the payment and save a bill in the counter app, offline** (ADR 0047 §13). F9 opens the payment panel the web counter uses: cash with change, UPI with the "money has arrived" tick, card, or a split; cash of ₹2,00,000 or more is refused. The bill is numbered on the PC from the counter's own series, one after the higher of the PC's last number and the server's, and kept with its entry for the server in one transaction. A6 sends it. Credit comes with A8.
- **Nothing prints yet.** The button says "Save", and the saved bill shows on screen with its number; printing comes with A5-2.
- **When the counter can't number a document, it says which and where to fix it**: Business → Settings, "Counter: …" under "Settings for", then "Invoice number format" or "Bill of supply number format".
- **The save refuses when the PC's clock looks wrong**: its date before the last saved bill's, or a clock gone back since it last saw the server, or 7 days without reaching the server.
- **A bill saved just before the app stopped is found again on restart**, by the UUID kept with the open bill since its first line, and the screen says it was saved. Saving the same bill twice never takes a second number.
- **A customer with a GSTIN but no address on file has their address typed on the bill**, which a tax invoice to them must print (Rule 46). It goes on that bill only.

### Security (A5-1)

- **The pull withholds a customer's address when their GSTIN is empty or blank, not only when it is missing**, with a unit test.

### Added (the counter's series and registered buyers' addresses, A5-0)

- **Every pull's first page tells the counter where its own numbering stands** (ADR 0038 amendment "the counter's series and registered buyers' addresses"). For invoices, bills of supply and credit notes, in this financial year and the next, it sends the prefix the counter's format gives and the last number the server has. A replacement PC therefore carries on after the last numbers an Admin recorded at the handover. A series the counter can't number (one the server numbers, say) is left out. The app keeps it, ready for A5-1 to number bills; nothing is numbered yet.
- **A customer with a GSTIN now reaches the counter with their address, city and PIN code**, which their tax invoice must print (Rule 46). Customers without a GSTIN still never do, and no customer's email does. The app's database gains the columns, and its next pull is a full one so customers already on the PC get their addresses.

### Added (hold and recall in the counter app, A4-2)

- **A cashier can hold a bill with Shift+F2 and bring it back with Shift+F9** (ADR 0047 §12). Up to 10 bills are held at a counter, kept in its encrypted database; any cashier signed in there may recall one. Who held it and who recalled it, and when, show on the bill. A recalled bill is worked out again for today, and anything whose price, tax or total changed is listed before the cashier carries on. No number is taken until the bill is saved (A5).
- **A held bill can be discarded from the recall list**, after a confirmation in the page. Who discarded it, when, its line count and total are recorded on the PC, never its items or customer; the app sends those records in A6.
- **The open bill survives a restart or crash**, and comes back only to the cashier who had it open. When another cashier signs in, it is held under its owner's name, even past the limit; the recall list then warns that more than 10 are held. Signing out with an open bill asks whether to hold it or clear it.
- **Held and open bills are never logged**, and a revoked or rejected device wipes them with its pulled data.
- The web counter is unchanged.

### Added (the counter app's sale screen, A4-1b)

- **A signed-in cashier can ring up a sale in the counter app and see its figures, offline** (ADR 0035 amendment of 28 Dec 2026). It is the web counter's billing screen: scan or search, quantity, packs, discounts within the cashier's limit, a customer by phone or GSTIN with their prices, and the receipt preview. Every figure is worked out on the PC by the ported bill builder from the counter's own data; nothing goes to the server. Taking payment and saving come later (A5), and F9 says so.
- **The counter bills only as the shop the server sent.** Without its company, GSTIN or state it shows no bill and says why, with what to do in the back office. The header shows the shop's name, its legal name (the business name when there is none), GSTIN, state, and the branch and counter with their codes.
- **Nothing searched for is logged**, on screen or in Rust.
- **Units show as the server shows them** ("₹300 / pc", Hindi symbols for the defaults), held to the server by a new shared fixture (`unit-symbols.json`).

### Security (dependencies)

- **`nette/utils` 4.1.6 → 4.1.7** (lock only), for advisory PKSA-n1cr-865k-z8y6 (GHSA-hccp-p4jh-xqp3): quadratic-time processing, a denial of service, in `Strings::toAscii()` and `webalize()`, published 26 Dec 2026. Laravel pulls it in through `league/commonmark`, `league/config` and `nette/schema`; the app calls neither function. `composer audit` is clean again.
- **`egulias/email-validator` 4.0.5 → 4.0.7** (lock only), for advisories PKSA-q5t3-8g8c-p7t9 (GHSA-gqww-hx7q-rvqm: SMTP command injection through an unfolded line break in a quoted local part, a comment or a domain literal) and PKSA-vkg8-98zx-4wms (GHSA-8fc8-4g95-gg3h: quadratic CPU use validating long Unicode domain labels), both published 28 Dec 2026 and affecting 4.0.5 and earlier. Laravel and Symfony Mailer pull it in. `composer audit` is clean again.
- **`league/commonmark` 2.11.1 → 2.12.0** (lock only), for advisory PKSA-xfng-ksst-nh51 (GHSA-5gh6-chcf-gvwv): a denial of service through unlimited fetching in its Embed extension, published 28 Dec 2026. Laravel pulls it in; the app doesn't use the Embed extension. `composer audit` is clean again.

### Added (the counter's bill builder, A4-1a)

- **The counter app can work out a bill's preview offline as the server does** (ADR 0035 amendment of 28 Dec 2026). `buildBill` in `packages/ui/src/calc` ports the server's bill builder and the preview's shape, with the same refusals by field: the customer, e-invoicing, the buyer's state, each line's pack, quantity, tax rate and HSN code, prices with and without tax, a registered buyer's exempt items, and discounts against the biller's limit. No screen uses it yet (A4-1b).
- **28 shared cases** (`bill-builder.json`) run through the server's builder in Pest and the port in Vitest, so neither can change alone. The GST state codes are a shared fixture too (`gst-states.json`), held to the table, for the counter app, which has no copy of it.

### Added (the shop in the counter's pull, A4-0)

- **Every pull's first page now carries the shop the counter bills as** (ADR 0038 amendment of 28 Dec 2026), so the counter app can work bills out offline in A4. It is the company of the counter's own branch, never another company of the business, with only what the shop prints or bills by:
  - the name, legal name, address and signatory, as a bill prints them;
  - the GSTIN and state code;
  - the branch and counter codes, for invoice numbers;
  - whether HSN codes need 6 digits this financial year and next (never the turnover itself);
  - when e-invoicing starts.

  No cost, margin or customer data. The recorded pull answers carry it, and a counter app built before A4-1 ignores it.

### Changed (the counter's log, after A2's staging)

- **Fields the logger blanked for no reason are renamed** so they show: the key's `store` (was `key_home`) on "Signed up" and "The PIN key was made", a pull's `checks_dropped` (was `pin_checks_dropped`), and a wipe's `checks` and `lockouts`. The redaction rule is unchanged: any field named with a word such as `pin` or `key` is still blanked.
- **The log says why a sign-in went offline or was refused:** "A PIN sign-in went to the offline check" with the reason (no answer, timeout, a 5xx with its status, or an unreadable answer), and "The server refused a PIN sign-in" with the server's word only (`wrong_pin`, `locked`, `paused`…). A cashier is named by membership ID; never a PIN or a typed name. A timeout is now told apart from no answer.

### Docs (the counter's screen timing)

- **Runbook `counter-timing.md`:** the dev PC's hand-typed screen timing is recorded as still to do. The seeded data was cleared on 28 Dec 2026 before the 11 searches were typed, so it needs seeding again first.

### CI (Pest in two shards)

- **The backend tests run in two shards** (ADR 0034 amendment of 28 Dec 2026), each with its own PostgreSQL 10.23 and migration. Pint, Larastan, `composer audit` and the privilege and repair checks run in shard 1 only. "CI passed" checks, by each test's ID, that the two shards together ran exactly the tests the suite lists (1,526 today): none lost and none run twice. The backend now takes 7 billed minutes instead of 5, for results about a minute sooner; the shards are uneven (Pest 92 s and 183 s).

### CI (the counter's Rust cache, warmed on main)

- **A new workflow, "Counter cache", warms the counter's Rust cache on main** (ADR 0034 amendment of 28 Dec 2026). It builds what CI's counter job builds and saves under CI's own key, so a counter pull request's first run restores it instead of compiling OpenSSL and SQLCipher from source (about 10 minutes down to about 4.5). It runs on pushes to main that change `Cargo.lock` or `rust-toolchain.toml`, weekly, and by hand; never on pull requests or forks, and its token only reads the repository.

### Added (the counter's cashiers, A2-2)

- **Cashiers sign in at the counter app with their PIN** (ADR 0023, A2-2): "Who's at the counter?" lists the cashiers the last pull brought who have a PIN; a cashier picks their name and types it. The sign-in goes to the server whenever it can be reached, and its answer decides, lockouts included.
- **Offline sign-in for a cashier who signed in online here within 7 days,** while the lease is valid (ADR 0023 §6). After each online sign-in the app keeps a verifier, never the PIN, made with a PIN key in the PC's key store that can't be exported, with that sign-in's counter permissions and limits. A temporary PIN never works offline.
- **Which keyed function the TPM took:** on the dev PC, neither the TPM nor Windows' software store can make an HMAC key through CNG (`0x80090029`), so the PIN key is RSA-2048 signing with PKCS#1 v1.5 padding (deterministic; never PSS). The app tries HMAC first and logs which it got. On a PC whose device key is only in software, Argon2id (64 MiB, 3 passes; 279 ms on the dev PC) goes under it, with a new salt per cashier at each online sign-in (ADR 0023 amendment, "the offline check as built"). The stored verifier is the SHA-256 of the signature, never the signature, which could be checked against the public key without this PC's key store (tested).
- **Locked offline until online:** 5 wrong PINs in a row offline lock that cashier offline until they sign in online, where the server's state decides (ADR 0023 §6). The counter says "Locked: too many wrong PINs. Connect the counter to the internet, or ask another cashier to sign in." No time or restart ends it, because pulling the network cable forces the offline check. 10 failures in 15 minutes pause PIN entry on the counter for 15, on the monotonic clock; a restart begins the pause again in full.
- **Offline checks are wiped** with everything pulled on a revoke or rejection (and the PIN key deleted), all of them when the lease runs out, and one cashier's when the pull drops them or their PIN changes, or 7 days after their last online sign-in here.
- **A temporary PIN is changed first,** online only; any cashier may change their own PIN while online. The new PIN gets a new verifier.
- **Sessions end after 5 minutes without a key or a click, and after 12 hours,** counted on the counter. An online session's heartbeat reaches the server at most every 30 seconds.
- **Offline failures, locks and sessions wait in the encrypted database** (`pin_events`) for the push (A6), at the counter's own time. Nothing secret is logged: the tests check that no PIN, session token or verifier reaches a log line.
- **`argon2` 0.6.0** (default features off, `zeroize` on; approved by Nitin, 28 Dec 2026) adds five crates to `Cargo.lock`: argon2 0.6.0, blake2 0.11.0, base64ct 1.8.3, ctutils 0.4.9 and cmov 0.5.4, all MIT or Apache-2.0, reusing digest 0.11.3 (no digest 0.10). 452 packages become 457.

### Added (the counter's device, A2-1)

- **The counter app signs up with a code from the back office** (ADR 0022 amendment of 28 Dec 2026): the code and a name for the PC, typed on the counter. The app makes the device's key, ECDSA P-256 that can't be exported, in the TPM where it can, else in Windows' software key store, and sends only the public key. It then shows the key code to compare on the Devices page.
- **Approval moves the screen on by itself:** the app asks for a token every 15 seconds, signing each one-use challenge with its key. Tokens stay in memory and are replaced every 50 minutes.
- **Live pulls:** once approved, the counter pulls at once and then every 5 minutes, page after page into A3-2's tables, so items become searchable. A failure waits 30 seconds, doubling to 5 minutes. The screen shows the counter's name, branch and counter, when items were last updated, and until when it works offline.
- **The offline lease** comes from each token and heartbeat. It fails closed when the PC's clock is behind a time the device has already seen.
- **The escrow blob goes up** when a pull names an escrow key and doesn't list this database key as held. Until the server has its key, it answers 409 `no_escrow_key`: the blob is kept and sent again at the next pull.
- **Revoked or rejected:** everything pulled (items, prices, customers, cashiers, settings, the search and the pull's place) is wiped in one transaction before anything else, and the screen offers a new sign-up. The device's key and record stay, for its last batches (A6). An inactive business keeps its data.
- **The Devices page warns before approving a PC whose key is only in software:** "Key kept in software (no TPM)", since anyone who can sign in to that PC's Windows account could copy the device's key.
- **The HTTP client is `reqwest` 0.13.5 with the features the updater already builds** (native-tls through Windows' schannel, the system proxy, JSON; no rustls). `Cargo.lock` gains one line, `reqwest` in the app's own dependencies, and no crate: 452 packages before and after. HTTPS only, certificate checks on, 10 seconds to connect, 30 between reads, a minute a request.
- **A signature made by CNG is checked by the server too:** `server/tests/Fixtures/devices/cng-signature.json` (from a test key the app then deleted) is verified by the app's tests and by the server's `DeviceKey` in `CngSignatureFixtureTest`.
- **The offline PIN check is decided for A2-2** (ADR 0023 amendment of 28 Dec 2026): the keyed check in the TPM, and Argon2id under it on PCs whose key is only in software.

### Documentation (A3-2 merged, A2 planned)

- **The Phase 2 plan marks A3-2's code merged (#171)** and keeps its exit item open: lookup under 50 ms with 20,000 variants on the reference PC. A2 is planned in two PRs, with the offline PIN check an HMAC under a key in the device keystore (ADR 0023 §6).
- **The timing runbook** names where this Cargo puts the test program (`target\release\build\…\out`), sets the app's data folder aside before seeding, lists the searches to type, and clears the test data and its TPM key afterwards. The first screen try on the dev PC is recorded, marked indicative.

### Added (the counter's local data, A3-2)

- **The counter app keeps what it pulls in its encrypted database** (ADR 0038, ADR 0047 §8, as built, A3-2): a local table for each synced table, with the server's columns and no foreign keys, plus the cashiers and the settings. A2 fetches the pages; this applies them.
- **A page applies whole or not at all, with its cursor,** in any order: a variant that arrives before its item waits for it, and isn't found until then. Archived rows stay, and lookups leave them out. A party that is no longer a customer is deleted. A malformed page is refused, and the log names the table and column, never a value. A table or column this app doesn't know yet is skipped by name.
- **A full pull is the whole truth:** when it ends, rows it didn't bring are dropped (after a server restore, say), while the counter keeps working on what it had. `full_resync` forgets the cursor.
- **Finding items:** a barcode or SKU by `=` on an index (a 12-digit UPC-A finds its EAN-13; SKUs upper-cased, as the server keeps them), then names by FTS5, every word a prefix, 20 at most. **Hindi names keep their vowel signs** (`categories 'L* N* Co M*'`): "का" finds "काजू", not "किताब", which FTS5's default would. Only what can be sold is found.
- **Settings by type,** with the catalogue's defaults until a pull brings them, and the scan gap kept within 20 to 80 ms.
- **Every search is timed in three parts** (ADR 0047 §8): Rust's query, the bridge and the list painted. The parts are logged (numbers only, never what was typed) and the total shown under "Find an item". The 20,000-variant timings on the dev PC are in ADR 0047 §8; the reference PC's come by runbook `counter-timing.md`, and A3-2 closes with them.
  Each search is logged once. The first screen timing on the dev PC found the timing logged again on every frame while an answer was shown (a new frame function on each render reran the effect); fixed before merge, with a test on the browser's own frames.
- **Recorded pull answers** (`server/tests/Fixtures/sync/pull-answers.json`) drive the applier's tests. The server's `PullFixtureTest` holds them to what the pull sends, and `CounterSettingsFixtureTest` holds `counter-settings.json` to the settings catalogue, so a change on either side fails a test on the other.

### Documentation (checking the session lifetime)

- **The deploy runbook says how to check the session lifetime in effect:** `php artisan config:show session` shows `lifetime` 720 on staging and 30 on production. It reads the cached configuration, so a change to `.env` needs `php artisan config:cache` (or the next deploy) before it takes effect.

### Fixed (Hindi for short words with two meanings)

- **The date filters' "From" now reads "से" in Hindi**, not "कीमत का आधार" ("price basis"). The English text is the translation key, and the price details used "From" for where a price comes from, so every date range's "From" (Bills, Credit notes, the ledger, stock adjustments and the stock ledger) showed the pricing words. The price details now say "Price basis" (कीमत का आधार).
- A check of every short word used in more than one place found four more:
  - a receipt's change line said "बदलें" ("change it"): it is now "Change given" (लौटाए);
  - a shift with no difference on the Shifts page said "मिले हुए आइटम" ("items found"): it is now "No difference" (कोई अंतर नहीं);
  - the first row of a counter app credit note's differing figures said "Note" (नोट): it is now "Credit note" (क्रेडिट नोट);
  - when a device's entry arrived, on the Devices page, shared "Received" with a receipt's cash received: it is now "Received at" (मिलने का समय), and the receipt's "Received" is मिले.
- **`ShortWordsTest`** watches about fifty short words that mean different things in different places (From, To, Change, Credit, Note, Received, Returned and others). For each one in use, `tests/Fixtures/i18n/short-words.json` says what it means, its Hindi and every file that uses it. A new file using one, or a change to its Hindi, fails the test until someone checks that the Hindi fits there too. The glossary has the rule and the new words.

### Security (Carbon 3.17.0)

- **`nesbot/carbon` 3.16.0 → 3.17.0**, for two advisories published on 26 Dec 2026 that failed `composer audit` in CI: GHSA-5cvh-686p-h46c (medium, quadratic CPU time in `Carbon::translateTimeString()` on long localised dates and durations) and GHSA-3hfg-7jjg-93f8 (low, quadratic time in `CarbonInterval::createFromFormat()`). Our code calls neither directly. Nothing else in `composer.lock` changed.

### Added (the counter's encrypted database, A3-1)

- **The counter app keeps its data in an encrypted SQLite database** (ADR 0047 §7, as built, A3-1): `counter.db` in the app's data folder, SQLCipher 4.21.0 with SQLite 3.54.1 and OpenSSL 4.1.0, compiled from source into the app (`rusqlite` 0.44.0). The file has no readable header or text, and is refused without its key.
- **Its key is 32 random bytes, wrapped by the PC's TPM** for that Windows user, or by DPAPI only when no TPM key can be made the first time. `db-key.json` records the method, and unwrapping only ever uses that one.
- **A key that can't be unwrapped deletes nothing.** The database, its WAL and shared-memory files and `db-key.json` are moved aside together with one suffix (`.unopened-<UTC time>`). The screens say so plainly, in English and Hindi, and nothing else opens.
- WAL mode, full syncs, temporary tables kept in memory, and migrations written by hand, counted by `user_version`. A file from a newer app is left alone.
- **The escrow blob is made on the device** (RSA-4096 OAEP with SHA-256 and the device's label) and kept for A2 to send. The app builds in the escrow public keys in `server/resources/escrow`, and works with none.
- **A3-1 went ahead before the escrow key was generated** (Nitin, 26 Dec 2026). The Counter release workflow now refuses a release for a real shop until a key is in place (`counter/scripts/check-escrow.mjs`); "Test release" lets one through as before. A server test key is never accepted as the escrow key: the check refuses it even for a test release, and the build stops. Every start logs which escrow keys the build carries, or warns that it carries none and the database key isn't escrowed. The key is due before the first release to a real shop.
- The third-party notices now carry SQLCipher's, SQLite's and OpenSSL's licences, and their check fails if they don't name the versions built in.
- CI's Rust job and the release build name Strawberry Perl for OpenSSL's build (`OPENSSL_SRC_PERL`). `cargo-deny` allows SQLite's "blessing" and libtomcrypt's WTFPL for `sqlcipher-src` only.
- New crates, as approved: `rusqlite`, `libsqlite3-sys`, `sqlcipher-src`, `openssl-src`, `hashlink`, `fallible-iterator` and `fallible-streaming-iterator` (`docs/c0/crates.md` §10).

### Changed (the escrow key's drives)

- **The escrow private key goes on two plain USB drives, protected by its own passphrase** (ADR 0047 §7, Nitin, 26 Dec 2026). Windows 11 Home has no BitLocker To Go, and VeraCrypt isn't used.
  - Runbook `counter-key-escrow.md` §1 now generates the key and encrypts it in one command: PKCS#8 with AES-256-CBC under scrypt (N = 16384, r = 8, p = 32). The unencrypted key never reaches a disk, and the key never touches `C:`.
  - The passphrase is read into the PowerShell window only, checked twice, and handed to OpenSSL from there, never on a command line.
  - §2 and the twice-yearly check (§3) are updated for the new format.
  - Every command was run, as written, on a throwaway key, which was then deleted.

### Added (the counter key escrow, server side)

- **The server stores each counter's database key, wrapped on the device to the escrow public key** (ADR 0047 §7). The server can't open a blob.
  - `POST /api/v1/device/key-escrow` (the `device` ability) takes the escrow key's ID, the database key's ID, the label and the 512-byte blob.
  - It is refused unless the key ID is the current one, the label names the device sending it, and the blob is exactly 512 bytes of base64.
  - The same device, escrow key and database key is answered "already held", and the first blob is kept. A new database key adds a row and never replaces one.
  - It is limited to 10 a minute per address and 10 an hour per device.
  - Until an escrow key is configured, it answers 409 `no_escrow_key`.
- **A new table, `device_key_escrows`**, insert-only, with SELECT and INSERT for the runtime user, guards against UPDATE, DELETE and TRUNCATE, and a database check that ties each label to its device. Each blob is audited as `device.key_escrowed` with its SHA-256, never the blob itself.
- **A pull's first page names the current escrow key** and which of the device's database keys the server holds for it (`escrow`).
- The escrow public keys live in `server/resources/escrow/`, with their fingerprints in `config/escrow.php`, which names none yet. The counter app will carry the same keys, compiled in.
  - The release package carries `resources/escrow` and leaves out any `*.key.pem` there; the package test checks both.
  - `.gitignore` still ignores every `.pem` except `escrow-v*.pub.pem` in that folder and its test fixtures. A test fails if any file there holds a private key.
- `php artisan escrow:status` checks the keys and lists active devices with and without a blob. It never prints a blob.
- `sync:test-device escrow <device ID> [--db-key=N]` sends a test blob from the staging test device.
- **A new runbook, `docs/runbooks/counter-key-escrow.md`**: generating the RSA-4096 key offline with Git for Windows' OpenSSL, keeping it, checking it twice a year, and rotating it. Restore comes in a later PR, before A9.

### Added (the counter app's bundled OpenSSL rule)

- **No counter release goes to a real shop until its bundled OpenSSL is 4.1.2 or newer** (ADR 0047 §9, Nitin, 26 Dec 2026). A3-1 pins `openssl-src` 400.1.0+4.1.0, the newest published.
- The Counter release workflow's first step, `counter/scripts/check-openssl.mjs`, fails a release whose `Cargo.lock` carries an older OpenSSL.
  - **Test release**, a box on Run workflow, lets one through as a pre-release titled "TEST, not for shops", never published to the host while a real shop uses the app.
  - Pull-request builds pass with a warning.
- The 19 OpenSSL advisories affecting 4.1.0 (10 Nov to 22 Dec 2026) were read in full against what SQLCipher calls. None is reachable from the app, and the rule stands anyway (ADR 0047 §9).
- The release runbook (§3, §4) records the rule and the test release.

### Documentation (A1 done)

- The Phase 2 plan records A1 as done (#161 to #165), and the release runbook records the update test, passed on the dev PC on 26 Dec 2026: a broken signature and a version other than the one signed were refused, and the real update installed and reopened the app.

### Documentation (staging idle timeout)

- The deploy runbook notes that staging uses a 12-hour idle timeout for testing, and that production must keep 30 minutes (ADR 0017).

### Added (A1c, the counter app's installer)

- **A per-user installer for the counter app** (ADR 0047 §10): NSIS, no admin rights, installed into the Windows user's `%LOCALAPPDATA%`. On a PC without WebView2 it fetches Microsoft's bootstrapper while installing.
- **A release workflow** (by hand, on `main`) builds the installer on Windows, signs it for updates, and attaches the installer, its `.sig`, `latest.json` and `SHA256SUMS` to a draft GitHub Release. It never uploads to the server.
  - The signing secrets live only in the GitHub environment `counter-release`, open to `main` only, and each run waits for Nitin's approval. Only the release job uses it; pull-request builds stay unsigned.
  - `counter/scripts/update-manifest.mjs` checks the signature as the app will (the public key, the installer's bytes and the version it was signed for) before writing `latest.json`.
- `counter/scripts/bundler-tools.ps1` fetches the NSIS tools the build uses, pinned by SHA-256.
- **Third-party notices beside the app** (`THIRD-PARTY-NOTICES.txt`): every Rust crate the app ships (cargo-about 0.9.3), the npm packages in its screens, and the installer's NSIS. CI fails if a crate ships without its notice; the release regenerates the file and refuses one that differs from the reviewed copy.
- The installer's publisher is "Adaptive Enterprise Solutions".
- **Signed updates** (`tauri-plugin-updater` 2.14.1): an "App updates" panel checks `https://pos.adaptiveenterprisesolutions.com/counter-updates/latest.json` when asked, and installs only an installer signed by the update key for the version announced. Installing closes the app, runs the installer with a progress bar and opens the new version; a failed download or signature changes nothing.

### Added (the counter app's update folder on the server)

- **Each deploy keeps a folder for the counter app's update files** (ADR 0047 §10): `~/apps/local-pos/shared/counter-updates/`, made once if missing (755) and served as `/counter-updates/`. Deploys never empty, move or delete what is uploaded there.
- Its `.htaccess` lives in the repository (`deploy/counter-updates.htaccess`) and is copied in on every deploy: no folder listing, no scripts, and `latest.json` never cached. A release without it never goes live.

### Added (A1b-2, the counter app's print service)

- **The counter app prints receipts itself** (ADR 0047 §5), RAW to the chosen receipt printer, on 58 or 80 mm paper. The printer and paper are chosen on a new "Receipt printer" panel, which also prints a test receipt.
- **The shop's default printer is kept.** The app reads it before each print and puts it back afterwards, on every way out, and again 2 seconds later. If the app stops mid-job, it puts the default back when it next starts. "Let Windows manage my default printer" is never changed.
- **No print without the window and a deliberate action.** Every print needs a one-use token, issued and taken while the app's window is visible, not minimised, focused and in front. A reprint asks first, shows the print count and waits 600 ms before it can be confirmed.
- **A reprinted receipt is marked** "COPY" and "DUPLICATE / REPRINT", with the time and the print number. The drawer opens only for the original.
- Tests: a printer that fails partway (the default is still put back), a key sent to a minimised window (nothing prints), and a job aborted on the test printer (run on the dev PC).

### Fixed (Bills)

- **After "Print a copy", Bills shows the copy as printed**, with its copy label and "DUPLICATE / REPRINT" band, under "The copy as printed", until the page is left. Before, the marked copy was only in the print.
- An A4 or A5 copy from Bills now prints at its own page size and is labelled "A4 copy" or "A5 copy".

### Changed (A1b-1, reprints at the web counter)

- **"Print again" at `/counter` asks first** (ADR 0047 §5). It shows how many times the bill or credit note has printed, with Cancel focused and Escape to cancel. "Yes, print again" records the copy on the server, then prints it marked "Copy" with "DUPLICATE / REPRINT · printed <time>" at the server's time. If the copy can't be recorded, nothing prints. In an exchange, each document reprinted is recorded.
  - Only the user who saved the document, at that counter, can reprint it there (`POST /counter/copies`). Older documents, and other people's, are reprinted from Bills with `sales.reprint`.
  - Each reprint is audited as `sales_invoice.copy_printed` or `sales_credit_note.copy_printed`, with the till's paper.
- **After a save, focus goes to "New bill" or "New return"**, never to a print button. This includes a bill to a registered buyer, whose A4 copy is still one click away.
- **A saved document prints by itself only while the counter is the window in front.** Otherwise the screen says it wasn't printed and offers "Print the bill" (or "Print the credit note", "Print both"), which prints the original.
- **The reprint band now reads "DUPLICATE / REPRINT · printed <time>"**, in Bills too (ADR 0043 amended).
- The saved bill's status is on its wrapper, not its heading (axe `aria-allowed-role`).

### Added (A1a, the counter app's shell)

- **The counter app's skeleton** in `counter/` (ADR 0047): Tauri 2 and React on `packages/ui`, named "Local POS Counter" with the app ID `com.adaptiveenterprisesolutions.localpos.counter`. For now it opens one window that says the counter isn't set up yet, in English or Hindi.
  - One app per Windows user: a second launch focuses the open window.
  - Its data folder is per Windows user, under `%LOCALAPPDATA%`.
  - Commands are named twice (in `build.rs` and in the capability), with `core:default` only and a strict CSP.
- **Redacted logs.** JSON lines, kept for 14 days. Fields named for a PIN, key, token, phone number or GSTIN are written as `[redacted]`, and the same values are found by shape in any other text. A test fails if any of them reaches a line, by field, in free text, from the screens or from a panic.
- **The scan gap is a counter setting.** Settings → "Longest gap between a barcode scanner’s keys (milliseconds, 20 to 80)": default 35 ms, set for the business, a branch or a counter, and sent to counters in every pull. The detector moved into `packages/ui`, and the shared translation helpers with it.
- **Name search budgets per part** (provisional): query 20 ms, IPC and JSON 10 ms, render 15 ms, with timing marks.
- **ADR 0047.** It covers:
  - the process model, the data folder and the logs;
  - the print service's design for A1b, with the reprint rules on `/counter` too;
  - the unpushed-bills setting (default 24 hours), with a quiet 1-hour indicator;
  - the offline key escrow, with its runbook and threat model: the host holds only the public key;
  - WebView2 through the bundled online bootstrapper.
- **CI for the counter**, only when it or what it embeds changes:
  - Rust on Windows: rustfmt, Clippy with warnings as errors, and the tests;
  - cargo-deny 0.22.3 on Linux: GPL, AGPL and LGPL refused, MPL-2.0 flagged;
  - the screens' types, ESLint and Vitest in the frontend job, built with no network.
- The phase plan: A1 in three PRs, the reference PC's minimum spec (needed before A3), and the new wording for the unpushed-bills warning.

### Added (C0, the Tauri spike)

- **C0's result, on the dev PC** (`docs/c0/result.md`). The billing screen from `packages/ui` runs unchanged in WebView2. ESC/POS receipts for 58 and 80 mm pass through the Windows spooler as RAW, byte for byte. Scans are told from typing by timing. SQLCipher 4.21.0 with FTS5 finds a barcode in under 0.1 ms and a name in 1 to 10 ms among 50,000 items. The database key is wrapped by the TPM, with DPAPI as the fallback, unelevated. All figures are the dev PC's, not the reference PC's.
- **ADR 0046: Tauri 2 for the counter app** (TDR-6), provisional until the reference-PC measurements, with the decisions for A1:
  - the shop's default printer kept;
  - reprints only by a deliberate action, marked and audited;
  - lost keys covered by prompt pushing and a server-held backup;
  - the scan gap setting;
  - "Rs." on receipts;
  - a budget per part of name search.
- **The crates and npm package for A1** (`docs/c0/crates.md`), pinned with their licences, approved on two conditions: a CI check for licences and advisories, and each A1 tool asked for first.
- **CA question 35:** is "DUPLICATE / REPRINT" the right marking for a counter app's reprint?
- The throwaway spike's code stays in `spikes/c0-tauri/`, outside CI and the deploy. Prettier skips `spikes/`.

### Fixed (from #158's staging test)

- **The write-down and write-back forms return every refusal at once.** The reason, the day and each line are checked together, so an empty reason no longer hides a line's refusal until the next save. A locked day comes back with the lines' refusals too.
- **Refusals no longer outlive what they refused.** Showing the items again (after changing the day or the cost of selling) puts all of the last save's refusals away. Changing a line's NRV removes all of that line's refusals, not only the NRV's. This applies to both forms.

### Added (#121, part 2)

- **Stock → Write back a write-down.** This is provisional until the CA confirms (ADR 0032 amendment of 25 Dec 2026, CA pack questions 31 and 33).
  - **The offer:** each item written down on or before the day and still held, with what is left of its write-downs and the NRV its price gives. Any NRV may be changed.
  - **The limit:** each line writes back the rise in value, at most what is left of its write-downs, so stock never goes back above its cost. The newest write-down is written back first.
  - **Posting:** a WB voucher with a reason, Dr Stock, Cr Stock written down to net realisable value, value only. A backdated one takes the share of units that left since to Cost of goods sold on a second WB voucher dated today.
  - **Links:** a write-back and its write-downs link to each other on their run pages and voucher pages. A write-back is never reversed.
  - **One order per item:** no write-down or write-back of an item is dated before a later one of the same item at the branch.

### Changed (#121, part 2)

- **A backdated write-down's correction follows weighted average move by move.** Each move out since the day takes its share of the write-down, so stock bought after the day no longer counts as still written down. With no purchases since the day, the figures are the same as before.
- **Correction vouchers are labelled by what they do:** "Write-down correction" and "Write-back correction", on the vouchers list, the voucher page, the ledgers and the stock ledger.
- **The stock summary's footnote** now says the value is less any write-down and plus any write-back.

### Fixed (from #157's staging test)

- **A refusal under an NRV goes once the NRV changes,** on the write-down and write-back forms, and from the list at the top.

### Added (#121, part 1)

- **Stock → Write down to net realisable value.** This is provisional until the CA confirms (ADR 0032 amendment of 25 Dec 2026, CA pack questions 29 to 34).
  - **The offer:** choose the day and a cost of selling (an amount per unit or a share of the price). The page lists each item held below cost at its sale price without GST, less that cost.
  - **Posting:** change any line's NRV, give a reason and post. A WD voucher, Dr Stock written down to net realisable value (a new account under Direct expenses), Cr Stock, moves value only, no quantity.
  - **A backdated run:** it is dated its day for the quantity held then. The units that left since come back from Cost of goods sold on a second WD voucher dated today. The form and the run's page show the split per line.
  - **Rules:** it needs `stock.adjust` at the branch and the right to see cost. A write-down is never reversed: the write-back comes in part 2.
- **Value-only stock moves (quantity 0)** are allowed only with a value, and only on write-down and write-back vouchers (expand-only migration and trigger). The stock ledger and the voucher page label them "Value written down" or "Value written back", and count them neither in nor out.
- **On the web counter's shift strip and the Shifts page,** each correction is listed directly under the move it undoes, as the X and Z reports already did.

### Changed (from #155's staging test)

- **Undoing a director's cash in can leave their account in debit.** If a cash out still stands, the undo now gives the s.185 debit warning in its confirmation. On the web it needs the tick "I understand: undo it anyway". The reversal is flagged `director_loan_debit` with the debit. A counter app's undo is flagged and never refused. This is provisional until the CA confirms (ADR 0044 amendment of 25 Dec 2026, CA pack question 28).
- **X and Z reports:** each correction is listed directly under the move it undoes.
- **Phase plan:** #122 (DPDP erasure) is scheduled for Phase 3/4, to finish by 31 Mar 2027. #102 was already done in #116.

### Fixed (from #154's staging test)

- **The Shifts page now marks undone moves** as the web counter does. It had its own copy of the moves list, which ignored the undo data. Both now use the shared `MoveList`: struck through, "Undone · RV/…", and links between the move and its correction.
- **The X and Z reports pair an undone move with its correction.** The original is struck through with "Undone · RV/…", and the correction reads "Undoes … of …".
- **An undo's reversal reason uses the move's own label.**
  - A director's cash reads "Director's loan: cash in (name) recorded by mistake".
  - Proprietors and partners keep the owner's words.
  - This covers both the web and a counter app's correction. Reversals already posted keep their stored reason.

### Added (from #153's staging test)

- **The voucher page lists a voucher's flags** under "Posted by", in the same words as the X and Z reports.
  - An Income-tax Act section is cited by the voucher's date.
  - A missing or corrected cost shows only to those who may see cost.
  - The wording now lives in one place, `voucherFlagLabel` in `packages/ui`.
- **An undone cash move is marked in the shift's list** on the web counter and the Shifts page.
  - The original reads "Undone · RV/…" and links to its correction.
  - The correction links back to the move it undoes.
  - So a cashier doesn't count the cash twice by eye.
- **Reversals were already linked both ways on the voucher page.** A reversal shows "Reverses …" and its original shows "Reversed by …", undoes at a shift included. A test now holds this.

### Added (a loan account per director, S7b-3c part 2, ADR 0044 D2 to D6)

- **Each director of a company has their own loan account.**
  - Directors are added, archived and restored on the Companies page (with an optional DIN), by those holding `companies.manage` at the company.
  - Each director's account sits in a new built-in group, Directors' loan accounts, under Unsecured Loans, and is named after them.
  - A director's account archives with them once its balance is nil; until then it stays, so the balance shows.
  - The chart won't move, archive or restore a director's account, or take new accounts in that group by hand.
- **A director's cash names the director.**
  - At the web counter and on the Shifts page, a company's owner's cash has a Director field.
  - If the company has no director yet, the field is refused. The refusal links to the Companies page for those who may add one, and tells anyone else to ask an Admin.
  - From a counter app, a move carries `director_id`. Directors are synced to counters (ID, name and archived only). A move that names none, or one not in use, is held (`director_not_named`, `unknown_director`). An Admin decides it by choosing the director.
- **The warnings test that director's balance**, as on the move's day:
  - **Taking a loan in cash** counts what is already owed: ₹5,000 in on top of ₹18,000 owed warns.
  - **Repaying in cash** warns while ₹20,000 or more is owed, whatever the amount: ₹5,000 out against ₹50,000 owed warns.
  - **A cash out to a director owed nothing** warns only that their account is left in debit.
  - An Admin deciding a held move sees the same warnings for each director, and the voucher keeps the flags.
- **The shared Directors' loan account is left as it is.**
  - While it isn't at nil, every director's-loan warning says so, because the check may be too low.
  - The Companies page shows its balance, with a link to post the journal that splits it.
- **The test device** names a director (`"director"` or `"director_id"`); `shift-directors` needs `--var director=<name>`.

### Changed (S7b-3c part 2)

- **The X and Z reports' debit flag** reads "Director's loan account left in debit".
- **The CA pack**:
  - question 23 is now about a loan account per director;
  - question 24 explains the per-director warnings, and the two limits on the debit warning (s.2(22)(e) only for a substantial shareholder and only up to accumulated profits; private companies' exemptions from Companies Act s.185);
  - new question 27 asks how to split the shared account.

### Changed (the Income-tax Act by date, S7b-3c part 1, ADR 0044 D1)

- **Warnings cite the section of the Act in force on the transaction's day.** The Income-tax Act, 2025 took effect on 1 April 2026. A director's cash on or after that day cites s.185 (loan taken in cash), s.188 (loan repaid in cash) and its penalty s.453. Before it, the same warnings cite s.269SS, s.269T and s.271E of the 1961 Act. This covers the web counter's and Shifts page's warnings and the X and Z reports' flag labels (by the day each move was recorded).
- **One table of the numbers**, `App\Tax\IncomeTaxSections`, copied in `packages/ui` and checked by one shared fixture, with 31 March and 1 April 2026 as the boundary cases. The 2025 Act's numbers for s.40A(3) (cash expenses) and s.2(22)(e) (deemed dividend) are still to be confirmed by the CA: until then a warning names the 2025 Act without a number.
- **The debit warning names the Companies Act, 2013** for its s.185, so it can't be read as the new Income-tax Act's s.185. The cash expense warning now cites its Act too.
- **The CA pack's question 12** has the table, with the candidate numbers found for the two to confirm.

### Added (the counter's calculators, A4a, ADR 0035 §16)

- **The server's pricing and tax rules in TypeScript**, for the counter app, in `packages/ui/src/calc`: invoice tax and totals, credit notes, prices from price lists, the document's kind, the s.34(2) cutoff, and the tax rate version in force on a date. They pass every case of the server's own fixtures in Vitest. Pest and Vitest read the same files, so neither side can change a rule alone. Nothing in the app uses them yet.
- **New shared cases**:
  - apparel's version before 22 Sep 2025 (5% up to ₹1,000, 12% above) at its boundaries, and a ₹1,999 shirt under both versions;
  - rounding on its own;
  - a partly returned bill;
  - the s.34(2) cutoff;
  - which tax rate version is in force on a date, checked against the database too.

### Fixed (from #148's staging test)

- **"Posted after the close" listed a counter app's own bills and pay-outs** from the close's push, compared with the device's close time, and showed a sale at its voucher's total (with the cost of goods), ₹250 for a ₹140 bill. A counter app's shift now counts from the server's settlement, so only what posted later appears (a held pay-out an Admin decided, say), and each line shows its document's own amount.
- **A counter app's vouchers said "Posted by the system".** The voucher page now names the device, its counter and the cashier: "Staging test device 2 (counter …), cashier …". This holds for vouchers already posted too.
- **"Total by reason" says what it lists**: "Total by reason, only where a reason has more than one move", as decided in #135.

### Documentation (the CA question pack)

- **`docs/ca/sample-receipts.md` is now one pack for the CA**, with a one-page summary for a single meeting. Every rule the software applies provisionally is a numbered question: the rule as built, where it lives in the code or decision records, and a question to answer yes or no. Questions 1–14 keep their numbers. Questions 15–26 add:
  - the credit note's particulars and marks (Rule 53);
  - the apparel slab;
  - the s.34(2) cutoff and posting a credit note after it;
  - books per GSTIN, stock and the cost of sales, valuation and retention;
  - the owner's cash by constitution, with one Directors' loan account and the s.269SS, s.269T and s.185 / s.2(22)(e) warnings;
  - held petty expenses.

### Added (pay-outs from the counter app, S7b-3b, ADR 0044 amendment)

- **A counter app's pay-outs and pay-ins post**: petty expenses, the owner's cash out and the owner's cash in, by the device, in the `CP` and `CR` series, dated the day the counter recorded them. Nothing is refused. A cashier without the right to pay it is flagged "Recorded without the right to".
- **A pay-out that can't post is held for an Admin**: an account that isn't a petty expense account, isn't in the chart or is archived, or no open financial year. The cash still counts in the drawer. Admins get a notice. On the Devices page, under "Pay-outs held before posting", an Admin posts it one of three ways, with a reason in the audit log:
  - as recorded, flagged "Not one of the petty expense accounts";
  - to another petty expense account;
  - to Cash short or over, to be recovered from the cashier.

  A correction from the counter undoes a posted pay-out (its voucher is reversed) or settles a held one (nothing posts).
- **Constitution of the business** (a company setting, provisional until the CA confirms). For a private, one person or public limited company, the owner's cash out and in is a director's loan, posted both ways to the new **Directors' loan account** (under Unsecured Loans) and labelled "Director's loan: cash out" and "Director's loan: cash in". For anyone else, or when not recorded, it stays drawings and capital.
- **Warnings on a director's cash** (provisional until the CA confirms). The web counter and the Shifts page ask for a second tick, and a counter app's move is flagged. None is ever refused:
  - s.269SS: cash in of ₹20,000 or more, a loan taken in cash;
  - s.269T: cash out of ₹20,000 or more, a loan or deposit repaid in cash (the penalty under s.271E equals the amount);
  - a cash out that would leave the Directors' loan account in debit, as a whole, on the move's day: the company lending to its directors (Companies Act s.185; a deemed dividend under s.2(22)(e)).

  A proprietor's or partner's own capital and drawings get none of these.
- **The X and Z reports show the shift by cashier**: bills, credit notes, cash taken less refunded, and cash moved in and out. Each cash move shows whether it is held and how its voucher is flagged.
- **Staging test device:** pay-outs (a petty expense names its account by name) and the scenarios `shift-pay` and `shift-directors`.

### Fixed (from #146's staging test)

- **A counter app's shift times were 5½ hours late.** The server stored a shift entry's time (open, handover, cash move, cleared bill, close) without its offset, so "2:31 pm +05:30" showed as 8:01 pm. Shift times are now read as bill times are, in UTC. The business date and close day are the counter's own calendar dates, as before. Rows stored by #146's staging test keep the late times: they are test data, and the shift tables are insert-only.
- **The X and Z reports show cleared bills' lines**: "1 cleared bill (2 lines)", and the most lines on one cleared bill when there are several.

### Added (shifts from the counter app, S7b-3a, ADR 0044 amendment)

- **The server receives a counter app's shifts**: the open, handovers, cash to and from the safe (and corrections), cleared bills and the close, each stored as the device recorded it. Nothing is refused; an entry that can't be read or contradicts the device's shifts is held for an Admin on the Devices page. Pay-outs and pay-ins from the counter app come in S7b-3b.
- **A device's close is recorded at once, and settles once every bill and note of its shift has posted or been decided.** Then a difference within the tolerance posts to Cash short or over, dated the close day (the first open day, reported late, if that day is locked by then). Beyond the tolerance it waits for approval on the Shifts page, which is refused until the close has settled.
  - The Shifts page and the device's card on the Devices page show "Waiting for N bills" while a close waits. The X and Z reports are marked provisional until the difference has posted.
  - When the server's own expected cash, UPI or card differ from the device's, the close is flagged "Expected figures differ from the counter’s", and the report shows the server's figures.
- One open shift per counter **and device**: a replaced PC's shift left open no longer blocks the new one. Closing such a shift is a known gap.
- The back office records no pay-outs on a device's shift: the counter app keeps its own drawer.
- **Staging test device:** shift entries and the scenarios `shift` and `shift-waiting` (runbook `sync-test-device.md` §3).

### Fixed (from #144's staging test, ADR 0037 amendment)

- **Replacing a counter PC across a year end.** The handover now asks for the last numbers of last financial year too, while that year is open, with one number per document type in each year. A PC that billed in March and was replaced in April can record its last March number. The new device starts after the right number in each year, and the March bills it never sent show as missing in that year's gap report. A number typed under the other year's field counts for its own year.
- **The number format preview at a company's level** shows one of that company's counters ("DEV2/2627/00001"), never another company's, or "BR" and "C1" when it has none.

### Fixed (from #143's staging test, ADR 0045 amendment)

- **Each company's bills print its own name.** A second company's bills and credit notes printed the first company's "Name shown on bills and screens". That setting is now each company's own. A document shows its company's value, or else the company's name. A business-wide value is copied to the first company by a migration, so its bills don't change.
- **A company with a GSTIN is added with its address.** Tax invoices and credit notes need the supplier's address (CGST Rules 46 and 53). The Add company form asks for it and refuses a GSTIN without it. A company without an address shows a warning on its card, with a link to its business profile.
- After "Company added", the form starts again, with the books beginning on the first day of the current financial year.

### Added (companies and branches, ADR 0045)

- **Companies and branches page** (Business → Companies and branches). It lists each company with its GSTIN, state, the day its books begin and its branches. An Accountant sees only their own company.
- **Add a company** (Admin: `companies.manage` for the whole business). It gets its own chart of accounts and financial years. Its books begin on the first day of the current financial year unless you choose another day.
  - A GSTIN decides the state, and its check character must be right. One company per GSTIN in a business.
  - Without a GSTIN, choose the state from real states and union territories. A new company is never in "Foreign Country" (96) or "Other Territory" (97).
  - A new company uses the whole business's settings until it sets its own. Company-only settings, such as petty expense accounts, start empty. Its counters number from 00001 in their own series.
- **Add a branch** (`branches.manage` at the company), with its main godown. A code the company already has is refused under the code.
- Existing Admins already hold both rights; nothing needs adding to roles.
- **Runbook:** `sync-test-device.md` §6 now sets up the cutoff company on this page.

### Changed (from #142's staging test)

- **Staging test device:** `sync:test-device push` now prints each document it sent, with its number and what became of it: posted, waiting to post, held with the Devices page's reason, or held for review.

### Fixed (from #141's staging test)

- **Staging test device:** the new scenario `over-return` sends a credit note returning more than is left of any bill (`--var bill=<number>`), as a counter that missed an earlier return would. The server holds it as "Returns more than is left", with Reject only. Running `returns` a second time sends nothing, because its first notes are refused on the device. The runbook now says so.
- Accepting or rejecting a held credit note on the Devices page now names it: "Credit note accepted and posted." and "Credit note rejected. The reason is in the audit log.", instead of "Bill …".

### Fixed (from S7b-2's staging test)

- **A held credit note now shows what became of its bill.** It was held because its bill was held. If that bill has since been rejected, the Devices page says so and offers only Reject. If the bill has since been posted, the page says "Its bill is in the books now" and offers Accept. The note's hold is still kept as it was held: the page works out the change when it loads, with two more queries however many bills are held.
- **A note held as "Returns more than is left" offers only Reject.** The page explains why: the bill's credit notes already in the books return what is left of it, and nothing can undo them. Accepting is refused on the server with the same sentence. A bill sent in the old format and a note whose bill was rejected say why in the same way.
- **The held note's message no longer says "only 0 pcs is left".** It now reads "but none of it is left on the bill", "only 1 pc is left" or "only 2 pcs are left".
- **Revoked devices show their counts again,** under "Revoked and rejected": bills posted (and how many have figures that differ), waiting, held, held for review, and the link to the counter's bills.
- **Runbook:** in the `returns` scenario, the note against the web bill of supply reads "Against a bill of supply" in the credit notes list. It does not read "No GST to reduce", which only applies to a note on a tax invoice with nothing taxable on it.

### Added (S7b-2: credit notes and exchanges from the counter app, ADR 0044 amendment)

- **Counter app credit notes are posted as printed**, by the device, with their cashier. Stock comes back at the sale's own cost. The server works each note out again from its bill's own tax and earlier notes; beyond the company's tolerance the note still posts, flagged "Figures differ from the server's", and its page shows both sets of figures.
- **A note never jumps ahead of its bill.** It waits while its bill hasn't come or hasn't posted, and posts on its own when the bill does. It is held while its bill is held, and if the bill was rejected it can only be rejected. A note that returns more than is left of a line is held too, naming the line.
- **GST after the cutoff.** A note printed as reducing GST after 30 November following its bill's year (or the annual return, if earlier) posts without reducing it: the tax goes into its value, and it is flagged for review.
- **Exchanges in one entry.** The note and the new bill it pays part of come together: both numbers are recorded, both documents post, and an Admin's decision covers both. If the new bill's number can't be recorded, the entry goes to the quarantine, where rejecting cancels both numbers.
- **Credit notes list:** filter by "Figures differ from the server's".
- **Devices page:** held credit notes and exchanges are named as such, with their reasons. Counts include posted notes, and an exchange counts once.
- **Staging test device:** scenarios now include returns, exchanges, notes against held, rejected and late bills, and a note after the cutoff (runbook `sync-test-device.md`).

### Fixed (S7b-2)

- `spomky-labs/pki-framework` (used by passkeys through `web-auth`) moves from 1.6.4 to 1.6.5 for advisory GHSA-p4fv-3wh4-fgcj, a slow check of crafted certificate chains (medium). Only the lockfile changes.
- On the Devices page, a held entry's "Sent by" no longer repeats a name: it reads "<device> (counter DEV1)" when the device and its counter share a name.
### Added (S7b-1: posting the counter app's bills, ADR 0044)

- **Counter app bills are posted as printed.** A bill a counter pushes is stored, numbered, then posted with its printed figures: lines, tax, round-off, total and payments. The device is the actor, and the cashier is the one who billed. Bills that waited since S7a post with `sync:post-waiting`.
- **Figures that differ.** The server works each bill out again at its own tax rate for the bill's date. Beyond the company's new setting, "Flag a counter app's bill when its figures differ from the server's by more than (₹)" (₹0 by default, at most ₹100, per line's tax and the total), the bill still posts as printed. It is flagged "Figures differ from the server's", and the bill's page shows both sets of figures. A stale tax rate is the usual cause: question 14 to the CA asks how the shop corrects it.
- **Bills held for review.** A bill that can't post is held with an Admin notice, never refused. The causes are:
  - figures that don't add up;
  - an item the server doesn't have;
  - no financial year for its date;
  - a customer the server can't match for a B2B or credit bill;
  - the old format from before the lines were sent.

  The Devices page lists the held bills, and an Admin accepts or rejects each one there. Accepting posts the bill as printed, with any gap to Round-off, flagged; a gap over ₹1 needs a reason. Rejecting needs a reason, and the number counts as cancelled. Both are audited.
- **Cash of ₹2,00,000 or more** on a counter app bill posts, flagged for review (s.269ST). The web counter still refuses it.
- **Who billed.** Bills and credit notes record their cashier, at the web counter too from now on. The bills and credit notes lists show the cashier under the counter. A counter app bill's page reads "<cashier> on <device>".
- **The Devices page** shows each counter's bills posted (with how many have figures that differ), waiting and held, and links to that counter's bills.
- **A test device for staging** (`sync:test-device`, runbook `sync-test-device.md`) enrols through the real device API and pushes signed scenario files. It runs only outside production, with `SYNC_TEST_DEVICE=true`. Its key never leaves the server's storage: the release package excludes it, CI checks that it does, and the runbook excludes it from backups. `forget` deletes it.

### Fixed (S7b-1)

- A counter's bill of supply is no longer refused by the database when it arrives: the received bills' document type check now includes it (ADR 0044 §7).
- On Bills and Credit notes, the summary of a refused filter sits above the filters, full width, instead of pushing From and To aside.
- An invoice line keeps the tax slab only when it is taxable, and its "prices include tax" follows the bill's.

### Fixed (from S8's staging test, ADR 0043 amendment)

- A filter the bills or credit notes list can't use (such as `?kind=gst_reduced` on Bills) no longer redirects back silently. The list leaves it out and shows why under its field.
- "As it printed" on a bill's page shows "Original for recipient", as the printed bill did, for tax invoices and invoice-cum-bills of supply saved at `/counter` since the marking shipped. Older bills show none.
- A credit note with nothing taxable on it, such as exempt goods back from an invoice-cum-bill of supply, is labelled "No GST to reduce", not "Reduces GST". This applies in the list, its Document filter and on its page, which now shows what the note does for GST.
- A field that links its own error message no longer has it read out twice by screen readers once the form shows its errors.
- A credit note to a GST-registered buyer is marked "Waiting for the buyer's ITC reversal" only when it carries tax. A note at 0% GST, with no tax on it, has no credit to reverse (ADR 0041 amendment). An expand-only migration relaxes the database check to match.

### Added (S8: bills and credit notes in the back office, ADR 0043)

- **Bills** and **Credit notes** (Sales, in the menu), per branch, newest first, 50 a page:
  - filters: days (today by default), counter, shift, document kind, payment or refund mode, a customer, and "flagged for review";
  - the count and total of everything the filters find, and the notice of counter bills waiting to post;
  - badges: "Exchange" on an exchange's new bill, "Partly returned" or "Returned", and the review flags: reported late, over the credit limit, sold at ₹0 cost (only for those who may see costs, with the day the cost was corrected), and on a credit note "Waiting for the buyer's ITC reversal";
  - each credit note names the bill it was against and, for an exchange, the new bill it settled.
- **The customer filter** finds a customer by phone or GSTIN in a POST, so the number stays out of the address bar and the server's logs. The list's address carries only the customer's ID.
- **A bill's page and a credit note's page:** the document as it printed, the counter and who saved it, the shift (with its bills), the voucher (linked for those who read the books), the review flags, the credit notes against a bill, and an exchange's notes and new bill.
- **Print a copy** at A4, A5, 80 mm or 58 mm:
  - a tax invoice or invoice-cum-bill of supply as "Duplicate for transporter" (A4 or A5 only), "Triplicate for supplier" or "Copy";
  - a bill of supply or a credit note as "Copy";
  - every copy with the band "Reprint · printed <time>". The copy is recorded in the audit log before the print dialog opens, and the page shows how many were printed and when the last was.
- **New permissions:** `sales.view` ("See bills and credit notes") and `sales.reprint` ("Print copies of bills and credit notes"), checked at the branch or counter. Admin, Manager and Accountant hold them in a new business; an Admin adds them to an existing Manager or Accountant role. Support access views bills but never prints a copy.
- **Links to bills** from each closed shift on the Shifts page, from a sale's or return's voucher, and from new notices of a bill over the credit limit or a bill or credit note reported late.

### Changed (S8)

- A tax invoice or invoice-cum-bill of supply printed when saved at `/counter` is marked "Original for recipient" (CGST Rule 48), on the receipt and on the A4 or A5 copy. This is provisional until the CA answers question 13.
- Each new bill and credit note saves the shop's display name, legal name, address and signatory as they were when it was saved. Copies of documents saved before this show today's details, marked "Shop details as they are today".

### Fixed (from S5-2's staging test, ADR 0042 §18)

- A bill, or an exchange balance the customer pays, of ₹2,00,000 or more opens the payment panel with no mode chosen, not Cash. Choosing Cash, or a cash amount in a split that reaches the limit, shows the refusal at once, before Save.
- The X and Z reports total cash moves by reason only where a reason has more than one move, under "Total by reason". A single pay-out no longer looks listed twice.
- Petty expenses can't go to Depreciation or Discount given, which are never paid in cash, nor to any account the software posts to itself.

### Added (S5-2: shift reports, the Shifts page and pay-outs that post, ADR 0042 amendment)

- **Pay out or in** from the drawer, with an amount and a note saying what it was for:
  - the owner's drawings (Dr Owner's drawings, Cr Cash) and the owner's cash in (Dr Cash, Cr Owner's capital), with the new `shifts.owner_cash` (Admin only);
  - a petty expense to one of the company's chosen accounts (Dr the account, Cr Cash), with the new `shifts.pay_expenses` (Manager and Admin for new businesses; an Admin adds it to an existing Manager role).
  - Each posts at once as a `CP/26-27/…` or `CR/26-27/…` voucher, dated the day recorded (a locked day posts on the first open day, reported late, with a notice), and counts in expected cash. Undo reverses it while the shift is open. The vouchers page doesn't reverse these.
  - Recorded from the counter's shift bar or the Shifts page. A move recorded elsewhere shows in the shift bar with who recorded it; the counter checks its shift every 30 seconds.
- **Petty expense accounts** (Settings, Shifts, company level): up to 10 active accounts under Direct or Indirect expenses, never one the software posts to itself. None are chosen to begin with.
- **Cash limits from the Income-tax Act** (old section numbers until the CA confirms the 2025 Act's):
  - cash of ₹2,00,000 or more on one bill, or on an exchange balance the customer pays, is refused in the payment panel and on save, alone or in a split: "Take the rest by UPI or card." (s.269ST);
  - a petty expense above ₹10,000 shows a warning and needs a second tick, never refused (s.40A(3)).
- **X and Z reports**, at 80 or 58 mm by the counter's paper, or on A4: handovers; bills, credit notes, exchanges and cleared bills; totals by mode; cash moves with their notes; expected, counted and the difference; the approval ("Approved by the person who closed it" when self-approved); and what posted after the close. The X report ("Shift still open") prints from the shift bar for approvers, and for the holder once blind counting is off. The Z report prints from the closed screen.
- **The Shifts page** (Counters and devices, Shifts), per branch: open shifts, closes waiting for approval and closed shifts in pages of 50. Approvers see every shift and approve there, as counted or with their own recount; anyone else sees their own shifts. Print the X report, reprint the Z report, pay out or in. The approval notice links to it.

### Changed (S5-2)

- When nothing on a bill or credit note is taxable, the receipt and the A4 and A5 copies leave out the zero CGST, SGST and IGST lines and the table of zero tax.
- The shift bar shows the date once ("Shift of 23 Dec 2026, opened 4:29 pm"), and both date-times once a shift runs past midnight.

### Added (S5-1: shifts at the web counter, ADR 0042)

- **Billing in a shift.** With `shifts.required` on (the default), a bill, return or exchange at `/counter` is saved only in an open shift that the user holds. The billing and return screens show only to the shift's holder. With it off, documents join the counter's open shift, if any.
- **Open a shift** with the float counted ("Float in the drawer (₹)"). There is one open shift per counter, checked by the service and again by the database.
- **Take a shift over.** Signing out never closes a shift. The next user at that counter who holds `shifts.own` is asked to take it over, with an optional count. A user without `shifts.own` can't bill there while someone else holds it.
- **Cash to the safe and change from the safe**, with a note. Each is recorded on the shift and never posted, because the drawer and the safe are one Cash account. Undo records the opposite move, after asking.
- **Close with a count:** cash as one amount, or by ₹500, 200, 100, 50, 20 and 10 notes with coins as one total, plus the UPI app's and card machine's totals if typed.
  - Blind by default (`shifts.blind_count`): what was expected shows only after the count is saved, by mode, with the difference ("Cash short by ₹10").
  - Closing is refused while the tab has an open bill, return or exchange ("Finish or clear the open bill first.").
- **Expected totals come only from posted documents:** float, plus cash taken, less cash refunded, plus or minus safe moves. UPI and card are what was taken less what was refunded. Credit is shown, never counted.
- **The difference posts** to the new account Cash short or over, against Cash, as a `CD/26-27/…` voucher dated the day the shift closed. That voucher is never reversed. An even count posts nothing.
- **Approval.** A difference beyond `shifts.close_tolerance_paise` (₹0 by default) waits for someone with `shifts.approve`, who gets a notice and approves at that counter. The approver may count the cash again first.
  - The person who closed it may approve only when nobody else at the branch can, and it is recorded as self-approved.
- **Cleared bills.** "Clear the bill" on a bill with lines records the shift, counter, user, time, line count and total, never the lines or customer.
- **A shift open over 24 hours** raises one notice to those who approve shift closes at the branch (`shifts:notify-long-open`, hourly).
- **Audited** as `shift.opened`, `shift.handed_over`, `shift.cash_moved`, `shift.closed`, `shift.approved` and `bill.cleared`. Available in English and Hindi, from the keyboard alone.

### Added (W2b-2: exchanges at the web counter, ADR 0041 amendment of 23 Dec 2026)

- **"Exchange for other items"** on the return screen, for those who may both take returns and bill at the counter. The goods coming back go into a new sale on the billing screen: scan, quantities, packs and discounts as usual. The returned bill's customer comes along and can't be changed. A walk-in bill stays walk-in, with "To bill a GST-registered buyer, take a return, then a new sale.". "Back to the return" keeps the new bill's lines.
- **One balance panel (F9):** "Return ₹…, new bill ₹…", then "Customer pays ₹…", "We refund ₹…" or "Nothing to pay or refund". The balance is paid as on a sale (cash received and change, the UPI QR and tick, card, credit within the limit), or refunded by mode as on a return (each mode's cap, the UPI and card ticks).
- **One save:** the credit note and the new bill in one transaction, keyed by the note's UUID. A resend returns the same pair. The note's whole value is set against the new bill through Exchange adjustments, which nets to nil. An even exchange (a size swap) has no other payment or refund. The new bill follows every rule of a sale: the B2B HSN length, the mixed-bill refusal, Rule 46(f) and the place of supply. A refusal of the return takes the cashier back to it.
- **One print job:** the credit note, a page break, then the new bill. "Print the new bill" and "Print the credit note" print either one again, and A4 and A5 copies print both. The note says "Set against bill …" and the bill's payment "Credit note …".
- **In English and Hindi**, from the keyboard alone. The open exchange is kept in the tab, without the customer, and comes back after a reload.

### Fixed (W2b-1)

- **A role without a limit shows "No limit"** on the roles list, at the counter's discount and in the refund panel, instead of ₹90,00,00,00,000 or 100%. The role editor says which figure means no limit, and amounts there and on the list have Indian grouping.
- **A credit note line shows its discount share** ("1 pc × ₹799 · Discount ₹39.95") on the receipt and the A4 and A5 copies, so the line adds up.
- **A credit refund reads "Credited to the account of QA Traders"**, not "Refunded by To the customer's account", and the refund panel says "₹799 comes off the balance of QA Traders.".
- **The return limit shows once**, in the refund panel.

### Added (W2b-1: returns at the web counter, ADR 0041 amendment of 23 Dec 2026)

- **"Take a return (Shift+F12)"** beside the bill at `/counter`, and the key Shift+F12, for those who hold `sales.return` at the counter. The open bill stays underneath and comes back with its customer afterwards.
- **Find the bill by its number**, in any case, with or without the counter's code ("2627/00005" at WEB1), within the counter's company only. Each line shows what was sold, what has come back and what is left. A bill not yet in the books says why instead of showing its lines, and the customer is shown by name only.
- **Choose what comes back** per line, in kg too. A quantity the line can't take is refused under it, and the note is worked out on the server as you type: taxable value or value, tax by rate, round-off and refund. A banner shows when the note reduces no GST ("GST can't be reduced: …", "No GST: against bill of supply …"). The preview writes nothing, not even a sequence number or a lock.
- **Refund by mode, or split,** with your return limit and each mode's cap shown before saving. Credit goes only to the bill's customer, saying how much comes off their balance. UPI and card refunds need a tick: "I have sent ₹… back by UPI." or "Refunded on the card machine.". The server refuses whatever the panel refuses, under the field.
- **The credit note,** numbered from the counter's credit note series (WEB1/R2627/0001) when saved, never printed before. It prints at 80 or 58 mm, with A4 and A5 copies on request, with every Rule 53(1A) particular, including the original bill's number and date and the signatory. The open return is kept in the tab, without the customer, and saving it again returns the same note.
- **In English and Hindi**, from the keyboard alone: F2 or Shift+F12 goes to the bill's number, F9 opens the refund, and Esc closes it.

### Added (S4: returns and credit notes, ADR 0041; server only, W2b builds the screen)

- **Credit notes against a sales invoice** (`sales_credit_notes`, their lines and refunds; insert-only). A return takes any quantity of any line, over as many notes as needed, never more than was sold, checked by the service and again by the database at commit. Each note is numbered in the returning counter's credit note series, saved and posted in one transaction, keyed by the UUID made when the return starts.
- **What a return refunds** (`App\Sales\ReturnMath`, with its cases in `tests/Fixtures/credit-note-tax.json`): each amount of a line is shared by running total, half up, so the last unit takes the remainder. The tax, its rates and the place of supply are the invoice's own, never worked out again. The note rounds by the invoice's own rounding rule, and a return that completes the bill refunds exactly what is left of it, round-off included: a full return nets the sale to nil.
- **The s.34(2) cutoff:** a note dated after 30 November following the bill's financial year, or after that year's annual return was filed if earlier, is a financial credit note. It carries no tax, posts the whole refund to Sales returns, says "GST can't be reduced", and its voucher is flagged `gst_not_reduced`.
- **The annual return's date** per company and year, on the Financial years page, under `financial_years.manage`, audited (ADR 0031 amendment of 23 Dec 2026).
- **Returns against a bill of supply** use the same series, with "No GST: against bill of supply <number>." (provisional, CA question 10).
- **A GST note to a buyer with a GSTIN** still reduces output tax, and is marked as awaiting the buyer's ITC reversal for the GSTR-1 and GSTR-3B data (s.34(2) proviso; provisional, CA question 11; no IMS yet).
- **Refunds by mode, split allowed**, adding up to the note exactly. Credit goes back only to the bill's own customer. No mode refunds more than the bill took in it unless the user holds `sales.approve`. A note above the user's return limit is refused: "This return is above your limit of ₹…. Ask someone with a higher return limit."
- **Refused:** a return against another company's (GSTIN's) bill, a note dated before its bill, and a bill not yet posted. Another branch of the same company may take the return: the note takes its counter's series and posts in the bill's company.
- **Posting a return** (`PostingService::postReturn`, voucher kind `sale_return`, numbered with the note's number): Dr Sales returns per rate, kind, B2B or B2C and place of supply, Dr output tax when GST is reduced, Dr Stock at the sale's own cost, Cr each refund mode, Cr Cost of goods sold, with Round-off. A note dated in a locked period posts on the first open day, reported late, with a notice to the owner and the Accountants.
- **Stock comes back at the sale's own cost**, into the returning branch's main godown, and the weighted average moves as for any stock coming in. Every return line restocks; damaged goods are out of scope.
- **Exchanges:** a credit note and a new bill in one transaction, the balance refunded or paid once. The settled part goes through a new built-in account, Exchange adjustments, which `permissions:sync` installs for existing companies; journals can't touch it, and `books:check` reports any exchange it doesn't net to nil for.
- **The credit note document** (`CreditNoteDocument`) with every Rule 53(1A) particular, for W2b to print.
- **The vouchers page** shows sales returns, their lines split like sales, and "GST can't be reduced" on a financial note's lines.
- **"Yes, clear the bill"** names the confirm button of "Clear this bill?" at the web counter, in English and Hindi.

### Fixed (W2a-2's staging findings, ADR 0035 §15)

- **The A5 copy fits the page.** Its lines table is laid out fixed at the 132 mm printable width, with set column widths. Value and Discount show only when a line has a discount, text is 9 px, words wrap and amounts break only after a comma, and the unit prints without the UQC. Measured in Chrome: three-line bills with and without a discount are 498.9 px wide, with nothing clipped.
- **The place of supply for a buyer who isn't registered follows the state recorded on the bill** (IGST Act s.10(1)(ca), provisional pending the CA). A Rule 46(f) buyer typed with another state is billed IGST, and the payment panel shows the place of supply as the state changes. Walk-ins with no address stay at the shop's state; registered buyers are unchanged.
- **The Rule 46(f) buyer's state starts blank** ("Choose the buyer's state"), never the shop's, and the save refuses it blank.
- **A refused line no longer shows "updating…"** forever.
- **With no credit left,** the refusal says "<name> has no credit left (limit ₹1,000). Take the payment by another mode."
- **The customer's Remove button is named "Remove the customer"**, apart from a line's Remove.
- **The buyer's refusals use ’**, in English and Hindi.
- **The party form's credit hint** now says billing checks the credit limit, and credit days come later.

### Added (W2a-2's staging findings)

- **"Clear the bill"** (button, or Shift+Delete in the list of lines) empties an open bill after "Clear this bill?": its lines, customer and payment. Nothing is saved or printed.
- **"Credit isn't turned on for this counter."** in the payment panel when a customer is chosen but Credit isn't among the payment modes.
- **A notice when a sale goes over a customer's credit limit**, to those who hold "Approve discounts, returns and voids beyond a cashier's limits" at the bill's branch. It names the bill and the customer, whose name is looked up when the notice is shown and never stored with it.

### Added (W2a-2: customers, B2B rules and A4 and A5 copies at the web counter, ADR 0035 §14)

- **"Choose a customer"** finds an active customer by a 10-digit phone number or a GSTIN (`GET /counter/customers`), with the phone masked for roles without `parties.manage`. The chosen customer is never kept in the tab's session storage, and creating customers stays in the back office.
- **Credit** is offered with a customer, and the save refuses a credit payment over their credit limit, saying what is left. Credit days come later.
- **B2B rules:** a registered buyer's bill needs each line's HSN code (at least 4 digits), and a bill mixing taxable and exempt items is refused ("For a GST-registered buyer, bill exempt items separately."). Above ₹5 crore of declared turnover, every line needs 6 digits (`App\Sales\HsnRule`, from the latest declaration for an earlier year).
- **Rule 46(f):** a bill of ₹50,000 or more to a buyer without a GSTIN asks for the buyer's name, address, delivery address and state in the payment panel, and the save refuses without them. They are saved on the invoice only (new `delivery_address` and `buyer_state_code` columns, expand-only), and the place of supply stays the shop's state.
- **The receipt prints the buyer**, and a saved bill offers "Print an A4 copy" and "Print an A5 copy": browser-printed pages with every Rule 46 particular and the tax by rate. For a registered buyer the A4 copy comes first, to sign. The deploy runbook's §5c says how to print them: `--kiosk-printing` would send them to the receipt printer.
- **The business profile** shows "Declare your turnover so the right HSN length applies." to a registered business with no turnover declaration, with a link to E-invoicing for those who may see it.

### Fixed (after W2a-1's staging test)

- **Tab into a restored bill's list chooses its last line**, so Delete, F4 and F8 work without an arrow key first.
- **A sale voucher's Sales lines show their split** ("Sales · Exempt", "Sales · 5% · B2C · Madhya Pradesh (23)") instead of two lines both labelled "Sales".
- **Sale vouchers have a narration** naming the counter and the payments ("Web counter 1 · Cash ₹439, UPI ₹500"), in English or Hindi.

### Added (W2a-1: saving and printing at the web counter, ADR 0035 §13)

- **F9 takes the payment and saves the bill.** The server builds it, numbers it in its document's series (a bill of supply in its own, a tax invoice and an invoice-cum-bill of supply in the invoice series), saves and posts it in one transaction (`App\Counter\WebCounterSales`, `POST /counter/invoices`). A refusal saves nothing and uses no number; whatever the preview refuses, the save refuses.
- **A bill is saved once.** The browser names it with a UUIDv7 when it starts. A retry, a double-click or a save whose answer was lost returns the first invoice and its number.
- **Payments:** one mode or a split that comes to the total; cash with the amount handed over and the change. Credit comes with W2a-2's customer picker.
- **UPI with a QR for the amount**, from a new setting, "UPI ID for the payment QR code" (company, branch or counter). The server draws it as SVG with `bacon/bacon-qr-code`, now a direct dependency pinned at 3.1.1, the version Fortify already installed. The cashier ticks "UPI payment received" under "Check the money has arrived in your UPI app. Never accept a screenshot."
- **The receipt prints at once** from the stored invoice, with its number and payments, at 80 mm or 58 mm. A save that fails prints nothing and keeps the bill. "Print again" while it is on screen; reprints come with S8.
- **The open bill survives a session expiry:** it is kept in the tab's session storage, per user and counter, and comes back after signing in again. It holds items and quantities only, and is cleared once saved.

### Added (before W2a)

- **Bills of supply have their own series per counter** (ADR 0035 §11, CGST Rule 49): a new setting, "Bill of supply number format", default `{CTR}/B{FY}/{SEQ:4}` (WEB1/B2627/0001; 16 characters with a 5-character counter code). `DocumentNumbering` numbers them by `issue()` at web counters and `record()` from a counter's device, and the database checks them like the other series. The series check refuses a format whose numbers could match an invoice's or a credit note's. A counter device may push bills of supply, and replacing its PC asks for its last bill of supply number too. W2a uses the series when it saves a bill.
- **The "Signatory name printed on bills" setting** (ADR 0035 §11, question 6): set on each company's business profile (Business settings), and a branch may override it in its settings list. The web counter's receipt preview prints it under "Authorised signatory"; left blank, the line is left out. W2a's receipts and A4 and A5 copies print it too.
- **The item form warns about a price in the band above a slab** (ADR 0030 amendment of 22 Dec 2026, provisional pending the CA): for an item whose tax rate has a price slab and whose prices include tax, a variant priced where neither rate fits (apparel: above ₹2,625 and up to ₹2,950) is saved and named: "At this price the 18% rate applies. ₹2,625 or less is taxed at 5%; ₹2,950.01 or more is clear of the band." The band comes from the rate in force today (`App\Sales\SlabBand`), with its lower edge exactly where billing changes rate. Pack and list prices don't warn.

### Documentation

- **The Phase 2 plan's order from S3 on:** three small PRs (the bill of supply series, the signatory name, the band warning), then W2a (saving and printing at the web counter), then S4, W2b (returns at the web counter), S5, S8 and S7b. W2 is split into W2a and W2b.
- **W2a in two PRs, and the buyer on a large bill** (ADR 0035 §13): W2a-1 saves and prints, W2a-2 brings the customer picker, the B2B rules, Rule 46(f) (buyer details typed on the bill and saved on the invoice only; delivery to another state out of scope) and the A4 and A5 copies. HSN length follows declared turnover: 4 digits on B2B lines without a declaration, 6 on every line above ₹5 crore. The deploy runbook's §5c covers printing at the web counter: the driver's paper, Chrome's `--kiosk-printing` and the cash drawer.
- **Dates corrected:** ADR 0008's amendment, ADR 0035 §12, ADR 0030's build note and the plan's "From S3 on" are dated 22 Dec 2026, not 23 Dec.
- **W2a's prints and UPI QR decided** (ADR 0035 §12, ADR 0008 amendment): A4 and A5 copies are pages the browser prints or saves as PDF, with no PDF library (a server-made PDF for email or WhatsApp is for Phase 3 or later); the 80 mm and 58 mm receipts both stay; the UPI QR is drawn on the server as SVG with `bacon/bacon-qr-code`, a pinned direct dependency from W2a; C0 names the Tauri counter's offline QR generator.

### Added (S3: posting a sale, ADR 0040)

- **A saved invoice posts as a sale voucher** through `PostingService::postSale`, in the transaction that saves it, by the user or device that issued it, numbered with the invoice's own number. Payments go by mode (Cash, UPI awaiting settlement, Cards awaiting settlement, or Customers naming the party), Sales one line per rate, kind (taxable, exempt, nil-rated, non-GST), B2B or B2C and place of supply, output CGST, SGST, IGST and cess per rate, and Round-off. Each goods line moves its cost from Stock to the new Cost of goods sold account at weighted average (the saved cost with nothing on hand), one move per variant from the branch's main godown. Posting the same invoice again returns the first voucher; a sale is never reversed, only credited (S4).
- **Payments are stored with the invoice** (`sales_invoice_payments`): one row per payment, cash with what was handed over (the change is never posted), credit naming the bill's party. The store refuses payments that don't add up to the total, with the reason, and a deferred database trigger refuses them at commit.
- **A bill is never refused** for a locked period (it posts on the first open day, reported late, and the owner and Accountants get a notice with its number and tax period), for having no cost (it moves out at ₹0, flagged "sold without a cost"), or for going over the customer's credit limit (flagged, with the amount over). Flags are kept in `voucher_flags`, for S8's review list.
- **New built-in accounts:** Cost of goods sold (Direct Expenses) and Output cess (Duties & Taxes), added to every company on deploy.

### Changed (S3)

- **Stock coming in below zero corrects the cost of sales** (ADR 0040 §5, amending ADR 0032). Opening stock and stock found now come in at their incoming cost, and the difference between the hole's cost at that rate and what was already expensed for it goes to Cost of goods sold in the same voucher, flagged "cost corrected". Selling 2 with no cost and then finding 5 at ₹100 leaves 3 pieces worth ₹300 and Cost of goods sold of ₹200. Before, the hole was filled at its own average and the incoming cost stayed in Stock. The stock adjustment form estimates values the same way, and takes a rate for the whole line where an item below zero has no saved cost.

### Added (before W2)

- **The HSN/SAC library is bundled and loaded by the deploy (ADR 0026 amendment).** The GST portal's published master (8 Dec 2026: 21,928 HSN and 681 SAC codes) is committed as CSVs under `server/database/data/hsn/`, with a README of its source, hashes and counts, and `scripts/hsn-xlsx-to-csv.php` to convert a newer workbook. Every deploy runs `hsn:import --if-changed` as the owner before the release goes live: it skips, writing nothing, when the files match the last import, and a failure stops the release. The runbook says to check the portal's file quarterly and after any GST rate change.

### Changed

- **Ctrl+K is labelled "Go to a page…"**, not "Search": it finds pages and actions, not records. The dialog, the box and its list say so too, in English and Hindi. Record search stays in Phase 3 (#102).

### Documentation

- **The CA questions have provisional answers** (Nitin's, 22 Dec 2026; pending a practising CA's confirmation before any real shop bills), recorded in ADRs 0030, 0031, 0032 and 0035 §11 and in the Phase 2 plan: books per GSTIN, with Phase 7's per-PAN report eliminating stock transfers between GSTINs; purchases to Stock and the cost of goods sold per sale; weighted average by default, FIFO optional, fixed for a year once it has outward moves; 18% for the apparel band, with a warning on the item form; retention; late credit notes as financial credit notes without GST; bills of supply on their own series per counter (`{CTR}/B{FY}/{SEQ:4}`, four digits as Nitin confirmed after the PR, so a 5-character counter code still fits 16 characters); B2B particulars; a signatory name; and Rule 46(f) on the bill's total including tax. The sample receipts show the bill of supply's own series. Backlog: #121 (write-down to net realisable value) and #122 (DPDP erasure of contact details).
- **Sample receipts for the CA** (`docs/ca/sample-receipts.md`): a tax invoice, a bill of supply and an invoice-cum-bill of supply as the counter prints them, with the questions to send with them. Their HSN codes are now the ones set on the staging items, and a seventh question asks about Rule 46(f): an unregistered buyer's details on bills of ₹50,000 or more, which the W2 plan requires.

### Fixed (after the second web counter tests on staging, ADR 0035 §10)

- **The taxable value included exempt, nil-rated and non-GST values.** A shirt at ₹799 (5%) and dal at ₹140 (exempt) showed "Taxable value ₹900.96"; it is now ₹760.96, with "Exempt ₹140" on its own line, on screen and on the receipt. `InvoiceMath` totals each kind apart (new cases in `tests/Fixtures/invoice-tax.json`), and saved invoices keep the split (`exempt_paise`, `nil_rated_paise`, `non_gst_paise`) and each line's tax kind, for GSTR-1.
- **F9 with a refused line opened the payment** with "Total: updating…". It now refuses at once: "Correct the bill first: see what needs attention." W2's save refuses on the server too.
- **While a line is refused**, the total says "Last good total: fix the line to update" instead of "updating…", since nothing updates until it is fixed.
- **The receipt's no-address warning** now says where the address is added: "Settings → Business profile" (Hindi too).

### Added (after the second web counter tests on staging)

- **Business profile in Settings:** the company's name, legal name, state and GSTIN, and the address printed on bills, each change audited. The counter's link for a business without a GSTIN goes there.

### Fixed (after the web counter tests on staging, ADR 0035 §9)

- **Counters and devices showed every counter as a counter app's.** The page now reads each counter's kind, so a web counter shows its badge and its link to `/counter`, and no "Create sign-up code".
- **A business without a GSTIN was charged GST on a "Tax invoice".** `/counter` and its preview now refuse to bill for it, and say why, with a link to the business profile for those who may change it. Bills without tax for unregistered shops are an open decision.
- **The receipt is titled by what the bill is:** a tax invoice when every line is taxable, a bill of supply when none is (no tax lines), and an invoice-cum-bill of supply when both are (CGST Rules 46, 46A, 49). The supplier's GSTIN is printed under the name. The rules have shared cases in `tests/Fixtures/document-kind.json`.
- **"1 pc", not "1 pcs"**, on the bill's lines and the receipt, in English and Hindi.
- **A round-off below zero shows as "−₹0.30"**, like a discount, on screen and on the receipt.
- **While a change is worked out or refused**, the bill keeps its last good figures, dimmed and marked "updating…", instead of "…" and "—".
- **The first page after sign-in.** A Cashier who signs in always lands on `/counter`, even if a back-office page was remembered from an earlier session. Anyone else whose remembered page they may no longer open goes to the dashboard instead of a refusal.
- The "Add a counter" form has a proper heading, no longer crowding the first field.

### Added

- **The web counter, first part (W1, ADR 0035 §8).** `/counter` is a full-screen billing page in the back office, online only. It shows the bill and saves nothing yet: W2 adds saving, numbering and printing after S3.
  - A "POS counter" button sits before the notification bell for anyone who may bill (`sales.bill`). A user who holds only the counter's rights (a Cashier) goes from the dashboard straight to `/counter`, without a way back to the back office.
  - A counter is now created as a counter app's or a web counter's, and stays that kind (`counters.kind`). A web counter takes no sign-up code or device; `/counter` offers only web counters, and only those the user's roles cover.
  - Scan a barcode, or search by SKU or name; `3*` before a scan adds 3. Change the quantity (F4), the unit or pack (Shift+F4), and the line or bill discount (F8, Shift+F8) within the role's limit. Remove a line with Delete in the list of lines, after asking. Take the payment with F9, with change for cash. Every step works from the keyboard and a scanner, in Hindi and English. Shift+F2 and Shift+F9 are kept for holding and recalling bills, which come with the counter app.
  - A scanned line shows at once. The totals come from the server's preview of the bill (S1's builder, dated today in India, nothing saved), say "Updating…" until the latest answer arrives, and never show an older answer. A refusal shows by its line.
  - The receipt preview has the full Rule 46 layout that the thermal receipt will use, for the CA to review before W2.
  - A new setting, "Address printed on bills" (`business.address`), for the company or a branch.
  - The billing screen, key map, receipt preview, and money and quantity formatting are shared components in `packages/ui`, which the counter app will reuse. Their strings are checked like the back office's.
  - Support access can never hold a `sales.` permission.
- **Where a counter resends from (ADR 0039 §11).** Every push and pull answer, and a push's 409 and 422 refusals once the device has proved its key, carries `accepted_through`: the highest sequence number up to which the server has every entry of the device, received or held. It stays below a gap (a jump, or a database restored to an earlier point), so the counter resends from the next one; A6 makes that a requirement, with sent entries kept for at least 30 days.
- **The trial balance says what it doesn't include yet.** Whenever a company has counter bills received but not yet posted, or held for review, the trial balance shows how many, with a link to the Devices page for those who may see it. Every later report on the books shows the same notice.
- **Counter sync: the push, first part (S7a, ADR 0039).** `POST /api/v1/sync/push` receives what a counter's outbox holds: bills, credit notes, PIN events and new customers.
  - **A deviation from architecture §8 step 3:** a bill is stored as received and numbered on receipt, then handed to a `BillPoster`, which leaves it waiting until S3 posts it (`php artisan sync:post-waiting`). The acknowledgement means "stored and numbered".
  - Batches are signed with the device's key over the whole body. Each entry has its UUID and its place in the device's sequence. A batch sent again gets the same answers, and nothing is stored twice.
  - A sequence number resent with other content (a forged batch, or a PC restored from a backup) refuses the batch. The device is marked "Needs attention" on the Devices page, audited, and the Admins get a security notice. A jump is accepted, audited and noticed.
  - Nothing a counter printed is refused. A bill whose number `record()` refuses or quarantines, a customer `PartyService` refuses, or an entry that can't be read is held in the quarantine with its reason, acknowledged, and noticed. An Admin accepts a held bill under its number or a corrected one, or rejects it with a reason; a rejected bill's number is marked cancelled (for GSTR-1 Table 13).
  - A revoked device pushes without a token, proven by its signature, for 90 days after the revoke, and everything it sends is held. The body is capped at 1 MiB and 200 entries, and pushes are rate-limited.
  - PIN events are audited with the device as actor, with both the device's time and the time received.
  - Counter customers are keyed by the counter's UUID: a GSTIN on file links to that party; a phone on file creates the customer and flags a possible duplicate.
  - The counter reports its unsent entries and its oldest unsent bill with each push and pull. The Devices page shows them with the last pull and push, bills waiting to post and entries held, and warns after an hour and after a day.
- **The Phase 2 plan** is kept in `docs/plan/phase-2.md`, with a status row per step.
- **Counter sync: the pull (S6, ADR 0038).** `GET /api/v1/sync/pull`, for devices with the new `sync` ability (counter tokens gain it at their next hourly refresh).
  - Every pull starts with who may sign in at the counter, in full, with PIN versions (anyone missing or changed is revoked there), and the counter's settings. Then come the changed units, tax rates, items, variants, packs, barcodes, price lists, customer groups and customers, parents first, 500 rows a page.
  - Archived rows are sent as such. Never cost or margin, and never a customer's email or address. A party that isn't a customer is sent as just that, so the counter drops it.
  - Each synced row carries `sync_seq` and `sync_xid`, set by a database trigger on every write. The next pull sends what has a higher `sync_seq`, plus what transactions still open at the last pull's snapshot wrote. A late commit is never missed, rows that tie are paged once each, and a long transaction elsewhere costs nothing.
  - Cursors are encrypted under a key derived from `APP_KEY` for this purpose alone, and bound to the device and the business's sync epoch. A cursor that won't open, or belongs to another device, gets `full_resync`.
  - `php artisan sync:reset {tenant|--all} --reason=…` makes counters pull again from zero, audited. The restore steps in the deploy runbook now run it.
  - A fixed number of queries per page.
- **`LICENSE.md`: proprietary, all rights reserved.** The README says so too. While the repository is public, seeing it grants no right to use, copy or distribute the code.
- **Device-issued invoice and credit note numbers (S2, ADR 0037).** A counter's device prints its own numbers offline; the server records them and never refuses what a printed bill carries.
  - `DocumentNumbering::record()` accepts the next or a later number (the gap is kept), an earlier missing number as a late arrival that fills its gap, and the same bill sent again (answered with its first record). It refuses a number from another financial year than the bill's date, another counter's prefix or a malformed number.
  - A number already recorded for another bill, or printed by a replaced PC after its handover, goes to the quarantine (`document_number_conflicts`) with an Admin notice and an audit entry. A jump of more than 1,000 is accepted, audited and noticed. A series nearing 90% of its highest number sends one notice.
  - A series is issued by the server or recorded from a device (`document_series.mode`), and only moves forward (`document_series_fixed` trigger).
  - **Credit notes** get their own format, `billing.credit_note_series_format`, by default `{CTR}/R{FY}/{SEQ:4}` (`GWL01/R2627/0001`, 16 characters). `SeriesCheck` now measures every format with the company's longest counter code and refuses a credit note prefix that overlaps an invoice prefix (CGST Rule 53).
  - **Replacing a counter PC:** after the old device is revoked, an Admin records the last numbers its receipts show, or confirms none are missing, on the Devices page (`devices.handover`, Admin only, audited). The skipped range is kept as a gap "lost with device X", with its reason, for GSTR-1 Table 13. If the old PC later syncs, bills up to that number fill their gaps and later ones are quarantined.
  - `NumberGaps` reads a year's gaps by counter, with their reasons, and the quarantine. Their pages come with the reports.
- **Sales invoices: tables and builder (S1b, ADR 0036 amendment of 22 Dec 2026).**
  - `sales_invoices` and `sales_invoice_lines`, insert-only. Each line keeps what it was taxed at: rate version, HSN/SAC, applied rate, cess, slab, tax basis and UQC.
  - `App\Sales\InvoiceBuilder` prices a bill and refuses, by field, what a save would refuse:
    - an inactive customer, or a registered buyer while e-invoicing applies;
    - items not for sale, or quantities that don't fit their unit;
    - a rate with no version on the date, or a mixed tax basis;
    - discounts beyond the role's limit, per line (its own plus its share of the bill's) and for the bill.
  - `App\Sales\InvoiceStore` saves a built invoice, for S3 to call when it posts.
- **Seven slab boundary cases** in `invoice-tax.json`, worked out by hand. `InvoiceMath` refuses a bill that mixes prices with and without tax.
- **Sales invoice tax (S1a, ADR 0036).** `App\Sales\InvoiceMath` works out an invoice's tax and totals from plain values, with no database:
  - gross, the line's discount and its share of the bill's discount;
  - the rate by the value of a piece after discount, with the higher rate in the band above a price slab;
  - CGST and SGST, or IGST, and cess, each half up per line;
  - the total rounded by `billing.rounding`, with the difference as round-off.

  `tests/Fixtures/invoice-tax.json` holds 15 cases worked out by hand, which the counter's TypeScript calculator will pass too. `TaxRateVersion::rateFor()` now shares the calculator's slab rule.
- **Rollback runs recorded** in the deploy runbook (section 3.1): back to #104 and forward to #105 on staging on 22 Dec 2026, both clean. Phase 1's rollback criterion is met.
- **ADR 0035: a web counter,** online only, at `/counter` in the back office. It comes after posting sales and returns (S3, S4), and before the Tauri app (A1), so billing can be tested on staging before the counter hardware arrives. Its billing screen is built once, in `packages/ui`, for both counters. Its numbers are issued by the server, and a bill is never printed unless it is saved.
- **Pilot runbook** (`docs/runbooks/pilot.md`): what the Phase 3 pilot business must meet, starting with an AATO under ₹5 crore, because B2B e-invoices with an IRN come in Phase 5.
- **Import packs** (Masters menu) from a CSV file, on the import framework (ADR 0033, amendment of 22 Dec 2026): a variant’s SKU, the pack’s unit and how much it holds, and optionally its barcode and price. Lines for the same item, unit and factor make one pack, each adding its variant’s barcode. A pack the item already has is skipped, saying whether the file’s price or barcodes differ. The file check refuses what the item form refuses, in the same words.
- **Import opening stock** (Stock menu) and **Import opening balances** (Accounts menu) from CSV files, on the import framework (ADR 0033, amendment of 20 Dec 2026). The file is checked first, with nothing posted, and confirmed by the uploader within 24 hours.
  - Opening stock: by branch code, an item’s SKU, barcode, or name and options, and a quantity in its base unit or a pack. The rate is optional, and only for roles that see costs; otherwise the saved cost is used.
  - Opening balances: by company, a party’s GSTIN, or name and phone, or exact name, with an amount and Dr or Cr. A party that is both a customer and a supplier goes on Customers when Dr and on Suppliers when Cr.
  - One opening voucher per branch or company, in parts of up to 500 lines, each posted whole. A refused part stops the import, and Carry on posts it once put right, never twice.
  - The check shows quantities in the base unit, values only to those who see costs, totals and the effect on Difference in opening balances. Adding to opening entries already there needs a tick.

### Security

- **league/commonmark 2.10.15 → 2.11.1** (a dependency of Laravel, lock file only), for advisory GHSA-3jp3-hwvj-8g9p of 22 Dec 2026: about 32 KB of Markdown could get past its table and placeholder limits and use up 128 MB of memory. `composer audit` failed CI on every branch until this update.
- **Privilege drift is repaired every minute**, instead of every 5 minutes. cPanel's grant synchronisation re-grants ALL on every table to its group role about twice a day, at 06:20 and 18:20 UTC (441 grants).
- **Each drift window is recorded:** the last clean check, when it was found and when it was repaired (UTC), and the rights that came back by kind, not every table. The record is in the log and the platform audit chain. `php artisan db:privileges:history` lists the windows, for the host.
- **CRITICAL only for something new.** A repaired drift of kinds already seen logs one WARNING, "Database privilege drift repaired (known recurrence)". A new kind of right, any other problem (a trigger, an owner, a missing guard), and a drift the repair can't fix stay CRITICAL.
- **No table relies on a missing grant alone.** These were append-only or read-only only because the runtime user lacked UPDATE or INSERT, which the re-grant brings back:
  - `device_enrolments`, `pin_peppers`, `turnover_declarations`, `einvoice_coverage` and `einvoice_coverage_withdrawals`;
  - `tenants`, `gst_states`, `uqc_codes`, `hsn_codes`, `migrations` and `user_tenant_directory`.

  New table-owner triggers `guard_update` and `guard_insert`, and `guard_delete` on the last two, refuse anyone but the owner, as `guard_truncate` does. The TRIGGER right can't disable, drop, rename or replace a trigger; `TableGuardsTest` proves both (ADR 0021, amendment of 19 Dec 2026).
- The deploy runbook explains the drift, how to read the log, and what to ask the host (section 8).

### Changed

- **The Items list names a tax rate once:** "Exempt (0%)", with a space, and "Apparel (5% up to ₹2,500 a piece, 18% above)" without the rates repeated after it, as the item form already does.
- **ADR 0038 amended:** every customer of the business goes to each counter (revisit only for separate customer bases or a slow pull), and the counter applies pulled rows without enforcing parent-before-child order.
- **A credit note series that would be too long now says "Credit note numbers at …"**, not "Invoice numbers at …".
- **Counter codes may have up to 5 letters or digits** (was 4), so an invoice reads `GWL01/2627/00001`.
- **A counter has one approved device at a time** (ADR 0022 amendment). Approving a second is refused until the first is revoked and its last numbers are recorded.
- **`vouchers.stock_move_count` is required** (contract step, ADR 0032). Any voucher still without a count is counted from its stock moves first, one business at a time. Every release since the column came sets it.
- **`roles.requires_two_factor` is dropped** (contract step, ADR 0027). No deployed release reads or writes it.
- **ADR 0031 amended:**
  - purchases of stocked goods debit Stock, and each sale moves its cost from Stock to Cost of goods sold at weighted average, which is what the stock ledger already enforces;
  - a counter bill dated in a locked period is never refused or held: it posts on the first open day, reported late, and is flagged for review;
  - books per GSTIN now cite CGST s.25(4) and s.35(1).
- **Local front-end tests need Node 24 from now on**, the version CI already uses (`.nvmrc`). `engines` in the root `package.json` is `>=24`, and the local development runbook explains installing Node 24 on Windows (nvm-windows or the nodejs.org installer). It prepares for Dependabot's #96 (jsdom 31 and Vitest 5, which don't start on Node 20).
- The support access tests move their own authenticator clock on between step-ups, instead of reusing an older code. Fortify 1.45 (Dependabot's #94) refuses a code from the step it last accepted, or an earlier one; 1.44 refused only the same code.
- The trial balance page builds its book only when there is a company. Larastan 3.16 found the second null check unreachable, which held back Dependabot's Composer group (#94). No change in what the page shows.

### Fixed (after the role tests on staging)

- **"No access", "Page not found" and "Page expired" are pages of the app,** translated, with a link to the dashboard and, for a signed-in user, the sidebar. They replace Laravel's bare "403 | This action is unauthorized." The status codes are unchanged, and API answers stay JSON. An address with no route answers 404 to every method, so a POST, PUT or DELETE where only a GET exists is a 404 now, not a 405.
- **A just-sent invitation says "Sending"** until its email goes, instead of "Expired · Expired on —".
- **Disabled drop-downs look disabled** (dimmed, with a not-allowed cursor), like the other fields: for example the item's tax rate for a user who can't change tax.

### Changed (CI, ADR 0034)

- **About a third of the Actions minutes per merged pull request, with the same checks.**
  - CI runs once per push to a pull request, not twice.
  - It doesn't run again on main: Deploy checks that main is the tree CI passed, and runs CI itself when it isn't.
  - The checks without a database share one job.
  - The tiny jobs run on the 1-CPU runner.
  - Changes only to docs and Markdown skip the tests.
  - "CI passed" is the one check to look at before merging.
- **Deploy runs CI first when main isn't exactly the tested branch:** now also when a merge commit changes files the branch doesn't have.
- **Dependabot's version updates are monthly:** one pull request per ecosystem, and majors in a pull request of their own. Security updates are unchanged.
- **A bot challenge from the host is named as such** in Deploy's summary ("the host's bot protection answered instead of the app"), so it isn't taken for a failed release. The deploy runbook says what to ask the host.

### Fixed (after testing #90 on staging)

- **Import items:** a tax rate written as the item form lists it ("Exempt (0%)") is accepted, as well as its bare name. The column guide lists this business's tax rates and units, to copy.
- **One spelling per item:** lines that spell one name differently ("Tea" and "tea") are refused, never made into two items. So is a name that matches an existing item except for capitals or spaces.
- **A SKU such as "12E3"** is no longer taken for scientific notation; only the shape Excel writes ("8.90123E+12") is.
- **Customers and suppliers without a GSTIN:** a line without a phone is skipped when a party of that exact name is there. A line whose phone no party of its name has is added as a new party, and the check says so.
- **"Nothing to add":** a check that would add nothing says so, with no Import button.
- **Plurals in English and Hindi:** "1 problem", "1 item will be added", "1 is already there", "1 customer" and the like, instead of "1 problems".

### Added (imports, ADR 0033)

- **Masters → Import items, and Import customers and suppliers:** upload a CSV UTF-8 file of up to 2,000 lines to add many records at once.
  - The file is checked first and nothing is saved. You see every problem by line and column, or what it would add and skip.
  - Then whoever uploaded it confirms within a day, and the import runs in the background while the page shows its progress.
  - Records already there are skipped, never changed. The check says how many differ from the file, and in which columns.
- **Clear reasons for files Excel saves wrongly:** a workbook, a file that isn't UTF-8, semicolons or tabs between columns, and numbers turned into scientific notation ("8.90123E+12"). Each says how to fix it.
- **A column guide and an empty template** on each page. The guide says to format SKU, barcode, phone and pincode as Text.
- **Items:**
  - Lines with the same name make one item with variants.
  - Units and tax rates are written by name.
  - A category or brand that isn't there yet is added.
- **Customers and suppliers:**
  - Each is placed by its GSTIN or address, as on the form.
  - A customer group that isn't there yet is added.
  - Credit columns need the right for the whole business.
- **Saving:**
  - Each record is saved through the same checks as the forms, and audited with the import.
  - An import that stops can carry on from where it got to.
  - A file imported before says when and by whom.
- **Rights:**
  - Imports need "Add and change items, variants and barcodes" or "Add and change customers and suppliers"; a cost column needs cost visibility.
  - Support access never imports.
  - A parties file's details are cleared a week after it finishes.

### Fixed

- **Adjust stock:** choosing a write-off reason no longer moves Date and Find down the page, so the first click on Find works. The GSTR-3B notice keeps its place under the reasons.

### Fixed (after testing #88 on staging)

- **Stock found while it is below zero** now brings it up to zero at the average value it went below zero at, and only the rest at the saved cost or a typed rate. Before, if the saved cost had changed since the write-off, the item ended at nil stock with a value left over.
- **The stock ledger fits a 1024px window:** the unit is in the In, Out and Balance headings ("Balance (kg)") rather than in every cell, and the voucher's kind and godown, and a "reported late" badge, wrap.
- **Quantities below zero show a minus sign,** "−2 kg", as values do, and one piece reads "1 pc", everywhere stock is shown.

### Added (after testing #88 on staging)

- **Writing off more than is on hand** now says so before saving ("Only 10 kg on hand: stock will go 2 kg below zero.") to anyone who can see the stock, and needs "I know, write it off anyway" ticked.
- **The nightly books check** also reports any item at a branch with nothing on hand but a value left over.

### Added (stock adjustments, ADR 0032 amendment)

- **Stock → Adjust stock:** write stock off with a reason (damaged, past its expiry date, short in a count, stolen, given as a gift or free sample, or other with a note), or add stock found in a count, at a branch's main godown. Each saving posts one voucher in its own series (SA/26-27/00001): Dr Stock written off, Cr Stock, or Dr Stock, Cr Stock found.
- **Valued at the weighted average** of what the branch has of the variant on the posting date, rounded half up. Taking the whole quantity on hand takes its whole value. With nothing on hand, the saved cost is used; with no saved cost either, someone who can see costs types a rate. A move's value is fixed when it is posted.
- **Stock can be written off below zero,** and found again: the Below zero list, the stock ledger and the voucher show it.
- **Two built-in accounts** for every company: Stock written off (Indirect Expenses) and Stock found (Indirect Incomes).
- **A goods write-off's voucher** shows its reason and "Input tax credit on these goods may need reversing in GSTR-3B; check with your CA."
- **Stock → Stock adjustments:** a branch's adjustments, latest first, with each item, quantity, value (for those who can see costs), reason, note and who posted it; filtered by days and reason, with what was written off and found in total.
- Adjusting stock needs "Adjust and transfer stock" at the branch; the list needs "See stock levels and movements". Support mode never adjusts stock.

### Changed

- **The stock ledger fits the page from 960px:** the godown shows under the voucher, not in a column of its own.
- **Amounts below zero always show a minus sign** ("−2,400") wherever rupees are shown, and an amount that isn't whole paise is caught in development and tests rather than showing blank.

### Fixed (after testing #86 on staging)

- **Stock values below zero showed blank:** a move out in the stock ledger, and a variant below zero on the summary and the item page. They now show with a minus sign ("−2,400").
- **A late-reported voucher in a stock ledger** now shows "Dated 1 Apr 2026, reported late", as in account ledgers.

### Changed (after testing #86 on staging)

- **Stock ledger, for those who can see costs:** a running "Value on hand" column, and the value at the end beside the totals.
- **The stock summary lists items A to Z,** then by variant, rather than in the order they were added.
- **A stock summary search that finds more than 50 items** says it shows the first 50.
- **Pack units in rates follow the base unit's rule:** "Rate (₹ / bag)", not "Rate (₹ / Bag)".
- **The item form's cost says per what:** "Cost per kg (₹, optional)", in the unit the item is counted in.

### Added (PR-14b: reading stock, ADR 0032 amendment)

- **Stock → Stock summary:** what a branch has on hand on any day, each variant in its base unit, with its value for those who can see costs. Search by name, barcode or SKU, and pick the branch.
- **Below zero:** the variants where more went out than came in, with their count beside the filter.
- **A stock ledger for each variant at a branch:** every move in or out between two days, with what was on hand before, a running balance, In, Out and what is on hand at the end, linked to each voucher for those who can see accounts.
- **The item page** shows stock on hand today at each branch you can see, with a link to each stock ledger.
- Seeing stock needs "See stock levels and movements" at the branch; support mode can read it.

### Changed (PR-14b)

- **Rates read "₹300 / pc",** not "₹300 per pcs": the saved cost in opening stock search results and the rate label use the unit's singular symbol.
- **Opening stock search results group an item's variants under its name,** each with its own Add button, SKU and saved cost.

### Changed (after testing #83 on staging, ADR 0032 amendment)

- **Opening stock, for those who can see costs:**
  - the saved cost is the rate's placeholder, per pack when a pack is chosen;
  - each line shows its value, and the total shows above Save;
  - an item with no saved cost is marked before saving, and the refusal says "Enter its rate".
- **Opening stock search results** show the base unit, the SKU and, for those who can see costs, the saved cost, so similar names can be told apart.
- **When the books are locked,** someone who can unlock them is sent to Financial years, rather than told to ask an Admin.
- **A voucher's stock** shows "50 kg in" or "50 kg out", without minus signs.
- **Journals can no longer post to Difference in opening balances.** Only opening balances and opening stock change it; a difference is cleared by correcting them. Reversals still post to it.

### Fixed

- **Stock moves could be added to an old voucher later** if they were worth nothing in all. Each voucher now records how many moves it was posted with, and the database refuses any more, as it already did for voucher lines. Existing vouchers were counted.
- **The Vite manifest check** counts a page only when it has its own key, as Laravel looks pages up, not when it appears only inside a shared chunk. A self-test covers the #81 manifest.

### Fixed (found on staging after #83)

- **The Vouchers list failed with a server error (500)** from #81 until this fix: its page was missing from the Vite manifest. The Inertia Vite plugin builds every file under `resources/js/pages/` as a page, including the page tests kept there, and with a test importing it the Vouchers page lost its own manifest entry.
  - Page tests moved to `resources/js/test/pages/`, so nothing under `pages/` is a test.
  - CI and the release package now fail unless every page has a manifest entry and no test is built (`scripts/check-vite-manifest.mjs`).
  - A unit test checks that every page the server renders has its file (`InertiaPagesTest`).

### Added (PR-14a: the stock ledger and opening stock, ADR 0032)

- **Stock → Opening stock:** what each item had in a branch's main godown on the day the books begin.
  - Find items by name, barcode or SKU, and enter a quantity in the item's unit or one of its packs.
  - Someone who can see costs may type a rate; otherwise the saved cost is used. An item with no saved cost needs someone who can see costs.
  - It posts Dr Stock, Cr Difference in opening balances in the opening balances series, and can be reversed like any voucher, with its stock.
  - It is refused once the day the books begin is locked, asking for an Admin to unlock it.
- **The stock ledger:** `stock_moves` holds each quantity in or out of a godown, in the base unit, with its value.
  - The database keeps every voucher's moves worth what it moves the Stock account by, checked at commit under row-level security, and refuses a move into another company's godown or of a service.
  - Nothing posted changes or goes.
- **A main godown for every branch,** made with the branch, and on deploy for existing branches.
- **The trial balance flags a difference in opening balances,** in red once the day the books begin is locked.
- **A voucher's page lists the stock it moved,** with values only for those who can see costs.

### Changed

- Journals can no longer post to the Stock account: stock changes only with stock entries, so the books and the stock agree.

### Fixed (after testing #81 on staging)

- **`books:check` counted nothing.** It did check each business's companies as that business, but it passed its counts by reference through an arrow function (`fn`), which captures by value. So it printed "Checked 0", and it would have lost a real difference too and still exited 0, so the scheduler's failure alert never fired. The counts now come back as values.
  - The command also checks that each business is actually on the database session before reading, and fails with a CRITICAL log if not.
  - A new test runs it as the runtime role, under FORCE row-level security, over two businesses and three companies.
  - A unit test now names any file that passes a reference through an arrow function. The other scheduled commands were checked and had nothing of the kind.
- **Anonymising a customer or supplier with a balance** is refused before the password is asked, not after. The same goes for anyone but the owner.
  - The party's page shows its balance in each company.
  - "Anonymise this party" is disabled while any balance is open, saying where.
- **Ledgers and the trial balance on narrower screens** (about 960px) keep Date, Debit, Credit and Balance in view.
  - In a ledger, the voucher goes under the date below 1280px, and on a phone the particulars do too.
  - The opening and closing rows now line up with the amounts whichever columns are hidden.
  - In the trial balance, amounts never wrap and names do.

### Added (PR-13c: ledgers and the trial balance, ADR 0031)

- **Ledgers:** the ledger of an account (from the chart of accounts or a voucher), or of a customer or supplier in a company (from the party's page). It lists the financial year so far, or the days chosen, by the day each entry entered the books. It shows the opening balance, a running balance with Dr and Cr, the totals and the closing balance, and what each line was against.
  - Income and expense accounts start each financial year at nil.
  - There are a hundred lines a page, and a later page brings the balance forward.
- **Accounts → Trial balance:** every account's balance on a day, in its group, with group totals. Last year's profit or loss shows as one row, and the page says whether the debits equal the credits.
- **Nightly check:** `books:check` checks every company's trial balance at 02:45 IST and logs any difference by ID only.
- **Anonymising a customer or supplier** is refused while they owe or are owed money in any company. Posting to a party and anonymising it can no longer pass each other.
- Built-in account names show in the reader's language on these pages too.

### Changed (after reviewing #80)

- **A reversal of a voucher in a locked period** keeps the original's date, for GST, and enters the books on the first open day, marked as reported late. The box is ticked for you. #80 moved the date itself.
- **The vouchers list** hides Narration on narrow screens, so Amount stays in view, and lets long narrations wrap.

### Fixed (after testing #79 on staging)

- **Reversing a voucher** now dates the reversal in the original's period: the day it was posted, or the first open day (box ticked, reason shown) when that day is locked. It used to default to today.
- **The owner's notice of an unlock** shows the reason.
- **Financial years:** once anything is posted, the day the books begin shows as fixed, without the form or the unlock hint.
- **Built-in account names in Hindi** on the voucher pages and forms, as on the chart of accounts.
- **Voucher numbers** no longer wrap in the list.
- **Opening balances** no longer take Stock-in-hand. Opening stock comes from the stock ledger (PR-14), so the two can't disagree.

### Added (PR-13b: vouchers and the Posting Service, ADR 0031)

- **Accounts → Vouchers:** everything posted to a company's books, newest first, with each voucher's lines and both of its dates.
  - **New journal:** debits and credits on any accounts, with the customer or supplier named on their lines. Debits and credits must be equal.
  - **Opening balances:** what each asset and liability held on the day the books begin. Whatever doesn't balance goes to the opening difference account.
  - **Reverse:** a posted voucher is never edited. Reversing it posts the same lines the other way round, with a reason, once.
- **Two dates on every voucher.** The document's own date decides GST and tax rates. The day it entered the books decides the ledgers and the lock. A journal or reversal dated in a locked period can be posted on the first open day instead, marked as reported late.
- **Numbers per company and year:** JV/26-27/00001 for journals, OB/… for opening balances, RV/… for reversals.
- **The database checks the books itself:**
  - every voucher balances (checked at commit, and refused when it can't see the lines);
  - nothing is posted on a locked day or before the books begin;
  - customer and supplier lines name a party, and no other line does;
  - nothing posted is changed or deleted, by the application or anyone else;
  - a voucher is reversed once at most.
- **Posted once:** sending the same entry twice posts it once. Sent again with different lines, it is refused and recorded in the audit log.
- **Support access never posts or reverses,** whatever write access the business approves (tested).
- **Changed:**
  - The day the books begin can't change once anything is posted.
  - An account with a balance can't be archived.

### Security (advisories published 16–17 December 2026)

- Lock file only, patch releases within the current minors: symfony/serializer, http-foundation, http-kernel, error-handler, mailer, mime and routing 8.2.0 → 8.2.2 (with event-dispatcher and var-dumper 8.2.1, and the mbstring and deepclone polyfills 1.44.1), and guzzlehttp/guzzle 8.7.0 → 8.8.1 with guzzlehttp/psr7 3.7.0. Clears the 35 advisories that failed CI on `main` and the scheduled security audit, and so blocked the deploy of 13a.
- Guzzle moves up a minor version: its fix was released only in 8.8.1.
- Our code doesn't use the Symfony Serializer. It comes in through Fortify → laravel/passkeys → web-auth/webauthn-lib, and passkeys are not turned on.

### Added (PR-13a: chart of accounts and financial years, ADR 0031)

- **Accounts → Chart of accounts,** one per company: Tally's 28 groups with plain words beside them, and built-in accounts for cash, sales, purchases, GST (with reverse charge) and common expenses. Add, rename, move, archive and restore your own. Existing companies get theirs with this deploy.
  - Accounts that bills will post to can be renamed only. Customers and suppliers stay under Customers and suppliers.
- **Accounts → Financial years:** the day the books begin, the open years, and a lock.
  - Each year opens by itself on 1 April; the next can be opened early. The setup wizard asks when the books begin.
  - **Locking:** nothing may be entered on or before the day the books are locked up to. Only Admins can lock and unlock. Unlocking needs a reason, is audited, and tells the owner.
- **Rights:** Accountants see and change the accounts of their company. Locking the books can't be given to any other role. Support can never change the books, even with approved write access.
- **Never deleted:** companies, branches and financial years join the never-delete list, as do accounts and their groups.

### Fixed (after testing #71 on staging)

- **Warnings after a save are seen:** the page scrolls to the list and focuses it, on items, customers and suppliers, and price lists. A price list's page now also lists prices just saved below cost, for those who may see it.
- **Apparel between ₹2,625 and ₹2,950** (tax included) is recorded as taxed at the higher rate (ADR 0030), with a test named for billing.

### Added (PR-12c: price lists by customer group, ADR 0030)

- **Masters → Price lists:** a list, such as Wholesale, takes an optional percentage off the normal price, and can fix the price of chosen items, variants and packs. Customer groups are put on a list; everyone else pays the normal price.
  - A pack's price is the list's own pack price, else the list's item price × the pack, else the normal pack price less the percentage.
  - Worked-out prices round half up to the paisa, or to the nearest ₹1 if the list says so. Fixed prices are charged as typed.
  - Each price is shown with and without tax, with the normal price, the MRP and where it came from. Cost and margin are shown only to those who may see cost; a price below cost is marked.
  - A price that includes tax can't be above the MRP. Lowering an MRP below a list's price saves it, and names the lists affected, with links.
  - A list can't be archived while a customer group is on it.
- **Each item's page** shows its price on every list; each customer group shows its list.
- **New permission "See price lists"** for Managers, Accountants and Inventory staff, given to existing businesses by a migration. Changing a list needs "Add and change price lists" for the whole business.
- **For billing and the offline counter:** one price resolver, with no database queries, whose result says where a price came from in values that never change. Its rules are in a file of test cases both will run.

### Changed (after testing #67 on staging)

- **Validation messages say what to do,** in English and Hindi, in every form: "Choose a pack unit.", "Enter how many kg are in one pack." instead of "The unit id field is required." `ValidationMessagesTest` fails on any field without a name, any rule without Hindi, or any message showing a raw field name.
- **Anonymising a party asks for the password first** (the same rule as turning off two-factor sign-in), and the confirmation box says it can't be undone.
- **Customers and suppliers:**
  - a new customer starts as Consumer, and a new supplier as Regular. Typing a valid GSTIN switches Consumer or Unregistered to Regular;
  - "Add a party" and "All parties" are now "Add a customer or supplier" and "All customers and suppliers".
- **Units read naturally:** "1 bag = 25 kg" and "Kilograms in one pack" (the symbol after a number, the plural in a sentence), in English and Hindi.
- **ADR 0015 records** why staff IP addresses and user agents are in the audit log, and for how long (DPDP). No code change.

### Added (PR-12b: customers and suppliers, ADR 0029)

- **Masters → Customers and suppliers:** one record per party with a customer flag, a supplier flag or both, shared by every company in the business.
  - GST registration: Regular, Composition, Unregistered, Consumer, SEZ unit, SEZ developer or Overseas.
  - The place of supply comes from the GSTIN's first two digits for a registered party, from the address for an unregistered party or a consumer (the business's own state by default), and is 96 Foreign Country for an overseas party. The database enforces it.
  - A GSTIN is checked for its format, check character and state, and only one active party may have it.
  - Phone numbers are stored as +91 and 10 digits. Another party with the same number is a warning after saving, not a refusal; so is a PIN code that doesn't match the state.
  - Credit limit and credit days are stored now (billing enforces them in Phase 2). Changing them, archiving and restoring need "Add and change customers and suppliers" for the whole business.
  - Search by name, or exactly by phone or GSTIN; filter by customers, suppliers, group and archived; 50 at a time.
- **Masters → Customer groups:** none to start with; a customer is in one group at most. Add, rename, archive and restore.
- **Personal data (DPDP):**
  - the audit log records a party's phone, email, address and a person's name by field name only, never the values;
  - every log channel redacts phone numbers, email addresses and addresses, and database errors no longer carry the values bound to their queries;
  - contact details aren't flashed into the session after a refused form, and no queued job carries them;
  - without "Add and change customers and suppliers", phone numbers are shown masked (98xxxxxx21);
  - the owner can **anonymise** a party for good: its name and contact details are blanked, the record and its GST details stay for documents, and it is archived. Refused while the party has a balance, once balances exist (PR-13c).
- Both tables are tenant tables under row-level security, never deleted, with `(tenant_id, updated_at)` for counter sync.

### Security (advisories published 1–9 December 2026)

- Lock file only: laravel/framework 13.44.1 → 13.46.0, guzzlehttp/guzzle 8.6.0 → 8.7.0, nesbot/carbon 3.15.1 → 3.15.2, and guzzlehttp/psr7 3.6.0 → 3.6.1 (Guzzle needs it). Clears the 14 advisories in issue #68 and after it, which blocked CI and deploys.

### Fixed (after testing #65 on staging)

- **The app's own field errors always show:** every form turns off the browser's validation (`noValidate`), so an empty field no longer brings up the browser's English popup. `required` stays on the controls for screen readers, and a Vitest guard fails if a form opens without `noValidate`.
- **A measured item may have count packs again** (ADR 0028 point 6, revised): rice sold by the kg can be bought in a 25 kg bag, and oil sold by the litre in a 15 l tin.
  - An item counted in pieces still takes count packs only.
  - A pack in the same kind of measure follows the fixed conversion (1 kg = 1000 g).
  - A pack in another kind of measure is refused (no litre pack for an item sold by the kg).
- **"Bag" (UQC BAG) is a default unit,** added to existing businesses by the next `permissions:sync` unless they already have a unit called Bag.
- **`jsdom` 27.4.0 is approved** for tests only (ADR 0008 amendment).

### Fixed (masters UI, after testing 12a on staging; ADR 0028 amendment of 9 Dec 2026)

- **Archive asks first, and everything archived can be restored:**
  - items, variants, packs, barcodes, categories, brands, units and tax rates (the default Non-GST rate included) ask in the page before archiving;
  - Restore needs the same business-wide rights as archiving, and is audited (`item.restored`, `item_variant.restored`, `item_pack.restored`, `item_barcode.restored`, `item_category.restored`, `brand.restored`, `unit.restored`, `tax_rate.restored`);
  - an item, variant or pack comes back with its barcodes that are still free, and the page lists any taken since. A SKU taken since is left off.
- **Form errors show next to their fields, all at once, in every form in the app.** A summary at the top links to each field, and focus and scroll move to the first. The page-level error banners are gone. A form that is refused for no particular field shows the reason in its own summary.
- **The top bar shows the page title** on Items, Add an item, the item page, and Categories and brands.
- **An archived item is read-only,** with a "This item is archived" bar and Restore.
- **The items list says "No active items"** when every item is archived, and links to them.
- **A barcode or SKU search shows the variant or pack it found,** with its own price.
- **Tax rates are sorted by kind, then rate as a number,** and each version shows its end date ("1 Jul 2017 – 21 Sep 2025"). The item form's tax list no longer repeats a rate the name already says.
- **Dates use one style everywhere** ("22 Sep 2025", never "Sept"), with a test.
- **Adding the first extra variant asks for the main variant's options too** (such as Size: M).
- **Pack units follow the item:** count units for an item counted in pieces, measures for a measured item.
- **The HSN field says the library hasn't been loaded yet** instead of "not in the code library", while it is empty.
- **Hindi:** pack and unit sentences use the translated unit names, not unit codes or English names.
- **Accessibility:** "Prices include tax" and "Show archived items" have names; the tax-rate slab checkbox no longer points at a hidden region.
- **After creating an item,** its page opens at the top.
- **The sidebar, sign-in pages and favicon** show a plain Local POS receipt mark instead of the Laravel logo.

### Added (front-end tests)

- **Vitest with Testing Library and axe-core in jsdom** (`npm test`, and a CI step): `FormErrors`, the date formatter, the tax-rate labels, and axe on every masters page. `jsdom` 27.4.0 awaits approval (ADR 0008 amendment).

### Added (the item master, ADR 0028)

- **Masters → Items:**
  - Search by name, or by exact barcode or SKU.
  - Filter by category and brand, and show archived items.
  - Pages of 50, newest first, with "Next page".
  - Each item shows its price, MRP, today's tax rate, and its HSN or SAC code, flagged if the code has since been retired.
- **The item page** adds or changes an item with its variants, packs and barcodes:
  - **Variants.** Every item has one main variant, and prices, barcodes and (later) stock attach to variants. Other variants carry up to 3 options, such as Size: M.
  - **Packs.** A pack holds a number of base units to 3 decimal places. Between units with a fixed conversion, the pack must use the conversion's factor: a 500 g pack of a kg item is 0.5.
  - **Barcodes.** EAN-8, EAN-13 and UPC-A check digits are verified, and UPC-A is stored in its EAN-13 form. A barcode is unique per business among active ones, and may point to a pack.
  - **HSN and SAC.** Codes have 4, 6 or 8 digits and must be in use when set. The library's suggested rate is shown with its source and date, and is applied only by "Use this rate".
- **Masters → Categories and brands.** Categories go two levels deep.
- **Rights:**
  - `items.manage` anywhere adds items, variants, packs, barcodes, categories and brands.
  - Changing an existing price, MRP, cost, tax rate, HSN code or "prices include tax", archiving, and renaming a category or brand need `items.manage` for the whole business.
  - Cost is in the pages, and accepted, only where the role's "Cost and margin visibility" allows it.
- **Setting `items.prices_include_tax`** (default on): copied onto each new item, which keeps its own flag. When prices include tax, the sale price can't exceed the MRP.
- **Migration:** creates `item_categories`, `brands`, `items`, `item_variants`, `item_packs` and `item_barcodes`. They are tenant tables under FORCE row-level security, never deleted (`guard_delete`), with SELECT, INSERT and UPDATE for the runtime user and an index on `(tenant_id, updated_at)` for counter sync. The migration writes no rows and no audit entries.

### Added (price slabs and earlier rate history, ADR 0026 amendment)

- **A tax rate version can carry a price slab:** one rate up to a price per piece or pair after discount, another above it. Masters → Tax rates shows it ("5% up to ₹2,500 a piece, 18% above"), and the forms take it in whole rupees. `TaxRateVersion::rateFor()` gives a piece's rate.
- **Two new default rates,** installed in existing businesses by `permissions:sync` on deploy (11 default rates in all):
  - **"Apparel (5% up to ₹2,500 a piece, 18% above)"** has both dated slabs: from 1 Jul 2017, ₹1,000 with 5%/12%; from 22 Sep 2025, ₹2,500 with 5%/18%.
  - **"Footwear (5% up to ₹2,500 a pair, 18% above)"** has only its 22 Sep 2025 version. Footwear's earlier limits differ from apparel's, so that history is left to "Add an earlier rate" or the Phase 6 import.
- **A rate's slab is per piece or per pair** (`tax_rates.slab_unit`), chosen when the rate is created and changeable with its name. The page says "a piece" or "a pair".
- **"Add an earlier rate" extends a rate's history backwards,** to dates before its earliest version and from 1 Jul 2017. It's audited as `tax_rate.history_extended`.
  - The database still refuses a past date between or after existing versions, for the owner too.
  - The trigger and the service both lock the rate before reading its earliest date.
- **Migration:** `tax_rate_versions.slab_threshold_paise` and `rate_above`, `tax_rates.slab_unit`, and the `tax_rate_versions_not_backdated` function replaced.

### Changed (font preload, ADR 0019 amendment)

- **The regular weight of Instrument Sans is preloaded** from its built URL (`<link rel="preload" as="font" … crossorigin>`), so the first paint no longer uses a fallback font. The release smoke test checks that the preloaded file ships.

### Documentation (the privilege repair's owner credentials, ADR 0021)

- **The deploy runbook now says the 5-minute repair uses the owner's credentials from the shared `.env`.** It also lists the only statements the repair runs: REVOKE from the group role, CREATE TRIGGER for a guard, and DROP TRIGGER for an unknown trigger.
- **`TableGuardsTest` pins this:** it records every statement the repair sends as the owner, and fails on a GRANT or anything else.

### Fixed (guard triggers survive a deploy, ADR 0021 amendment)

- **On the host, `einvoice_coverage_withdrawals` lost its `guard_delete` trigger during Deploy #45.** The previous release's 5-minute repair ran between the new release's migrations and its activation, and dropped the trigger as "not in the allowlist". The runtime user has no DELETE on that table, so nothing was exposed.
- **`db:privileges:check --repair` now installs missing guard triggers** as the owner role, and audits them (`guards_installed`).
- **It never drops a trigger while the database has migrations the running release lacks**, during a deploy or after a rollback. It logs a warning instead.
- **A CRITICAL "drift remains after repair" now says how to fix it** (the command, and the migration below).
- **Migration:** `2026_12_14_100000_reinstall_missing_guards` reinstalls every missing guard.
- **Deploy:** `activate` and `rollback` run the live release's repair straight after the switch (warning only).
- **CI** runs `main`'s repair against the branch's schema, then the branch's check must pass. It also drops a guard and checks that the repair reinstalls it.

### Changed (e-invoicing coverage is provisional until a document is issued, ADR 0026 amendment)

- **A correction to a year's turnover needs a reason,** shown on Masters → E-invoicing and audited.
- **A correction can withdraw e-invoicing coverage while it is provisional,** that is, until the business issues a document dated on or after its start. A mistyped ₹50 crore for ₹50 lakh can now be put right.
  - The withdrawal is a row in the new table `einvoice_coverage_withdrawals`, audited as `einvoice.coverage_withdrawn` with both declarations. Coverage rows are never changed.
  - If another year still shows coverage, that coverage is recorded instead.
  - Making coverage permanent once a document exists is left to the first invoice PR (a `TODO` in `EInvoicing::isFinal()`). After that, a correction is still saved, coverage stays, the audit log records `einvoice.correction_after_final`, and the page says "Coverage stays because documents were issued under it". This has a skipped test.
- **Coverage keeps the threshold it was recorded under,** so a later rise in the threshold doesn't withdraw it.
- **Migration:**
  - `turnover_declarations.reason` and the table `einvoice_coverage_withdrawals` are new;
  - `einvoice_coverage.threshold_paise` is filled for existing rows from their audit entries (₹5 crore), then made NOT NULL, with a default for the previous release only.
### Changed (self-hosted fonts, ADR 0019 amendment)

- **Instrument Sans is self-hosted:** the woff2 files and their licence (SIL OFL 1.1) are in `server/resources/fonts`, declared with `@font-face`. The build no longer downloads fonts from fonts.bunny.net, which made CI fail once on #58 with ETIMEDOUT.
- **The CSP's `font-src` is now `'self'` only** (it allowed `data:` too). The Vite dev server's origin is added in development.
- **CI and the deploy package build assets with the network blocked** (`scripts/offline.sh`). A build that tries to reach the network fails.

### Changed (e-invoicing corrections, ADR 0026 amendment)

- **Masters → E-invoicing lists the corrections behind each year's turnover.** Below each year's declaration in force are the declarations it replaced, marked "Replaced by a correction", each with who declared it and when.
- **Declarations for the same PAN and year are made one at a time** (an advisory lock), so each correction's audit entry names the one it replaced.
- ADR 0026 records that past tax-rate versions come with the Phase 6 Tally import, as an owner-run, audited command that refuses to run once the business has issued its first document.

### Added (HSN/SAC library and e-invoicing coverage, ADR 0026, PR-11b)

- **HSN/SAC library.** The platform table `hsn_codes` and the command `hsn:import`, which loads the GST portal's master saved as CSV (see `docs/runbooks/hsn-import.md`).
  - It runs as the owner role, in one transaction, and is idempotent. `--dry-run` writes nothing.
  - Codes that leave the master are retired, never deleted, and come back if they reappear.
  - Suggested rates come from a separate rates file, dated on or after 22 Sep 2025, with their source. They are only offered (`HsnCodes::suggestion()`), never applied.
  - Each run is recorded as `hsn.imported` in the platform audit chain, with each file's SHA-256 and the counts.
- **E-invoicing coverage by PAN.** A new page, Masters → E-invoicing, where aggregate turnover is declared per PAN and financial year (from 2017-18).
  - A PAN must e-invoice from 1 April after the first year whose turnover exceeds the platform threshold (₹5 crore), and stays covered.
  - Declarations and coverage are append-only and audited (`turnover.declared`, `einvoice.covered`). Declaring needs `taxes.manage` for the company.
  - New tenant tables `turnover_declarations` and `einvoice_coverage`, INSERT and SELECT only for the runtime user.

### Changed (PR-11b)

- **A manage key includes its view key,** for every pair in the catalogue. The role editor ticks the view key with its manage key and stores both.
  - **On deploy, in every business,** a migration gives each role the view keys of the manage keys it holds. It also gives the built-in Manager, Accountant and Inventory staff roles `taxes.view` and `units.view` where the business hasn't edited them.
  - Each role it changes gets one `role.permissions_granted` audit entry, as the system actor. That is typically 3 per existing business.
- **A later tax-rate version dated before today is refused by the database too:** the new trigger `tax_rate_versions_not_backdated`. A rate's first version may still have any date from 1 Jul 2017. A business can no longer enter a rate's past changes; see the ADR 0026 amendment.
- **The e-invoicing threshold's label** is now "E-invoicing applies once yearly turnover exceeds (₹)".
- **ADR 0026 is Accepted.**

### Added (two-factor sign-in by business, ADR 0027 amendment)

- **A business can require two-factor sign-in of its Admins and Accountants:** Settings → Security, for the whole business. It is off by default, needs `settings.manage` for the whole business, and changes are audited.
  - When it is on, those users are sent to set it up and can't turn it off.
  - An owner without two-factor is never sent to set it up, so turning the setting on can't lock the owner out. Once theirs is confirmed, it stays on.
- **A suggestion to set up two-factor sign-in** for owners and Admins without it. "Not now" hides it for 30 days.
- **Platform → Tenants shows whether each business's owner uses two-factor sign-in.**
  - The owner is noted on the tenant whenever ownership is set up or transferred, and audited as `tenant.owner_recorded`.
  - Existing businesses get theirs from `permissions:sync` on the next deploy. Until then, the card says "not known".
- **Migration:** `users.two_factor_prompt_dismissed_at` (nullable, expand-only).

### Changed (two-factor sign-in, ADR 0027)

- **Two-factor sign-in is each user's choice,** except for Super Admins. Admins, Accountants and everyone else in a business may turn it on or off on their Security page. This replaces brief §6 and ADRs 0004, 0017 and 0018 on this point.
- **Super Admins must keep it on.** The Security page no longer offers to turn it off, and the server refuses the request. Before, it was offered and then locked the account to the Security page.
- **Roles no longer require two-factor sign-in.** The role editor's option and the roles list's badge are gone. The `roles.requires_two_factor` column is no longer read; a later release drops it.

### Added (tax and unit masters, ADR 0026, PR-11a)

- **GST states.** The platform table `gst_states` replaces `config/gst.php`, and `companies.state_code` references it. The foreign key was added `NOT VALID`, then validated.
  - 25 and 28 are legacy: existing companies keep them, and new or changed companies can't choose them.
  - 96 Foreign Country is a place of supply only.
  - 97 Other Territory is included.
  - Each state records whether a sale within it carries SGST or UTGST.
  - The setup wizard lists states in code order. Before, the browser put 10–97 ahead of 01–09.
- **Units.** Units map to the GST unit codes (UQC, the platform table `uqc_codes`) and set the decimal places a quantity may have. Fixed conversions are kept as `numeric`, at most one in use between two units. Both are archived, never deleted.
- **Tax rates with dated versions,** and the resolver `TaxRates::on()` / `onMany()`, which resolves by document date in India.
  - A rate's first version may be dated any day from 1 Jul 2017. A later change takes effect today or later.
  - A version in effect can't be changed. The `tax_rate_versions_frozen` trigger refuses that for the owner too, and while cPanel's re-grant is in place.
  - `cess_rate` is kept for older documents only. Cess ended on 1 Feb 2026.
- **Defaults for every business:**
  - tax rates: GST 0%, 5%, 18%, 40% (from 22 Sep 2025), 3% and 0.25%, plus Exempt, Nil-rated and Non-GST;
  - 14 units, with the conversions kg→g, l→ml, m→cm and dozen→pieces.

  New businesses get them on creation. Existing businesses get them from `permissions:sync` on the next deploy. Defaults the business has renamed, changed or archived are left alone.

  On that deploy, each existing business got 28 audit entries:
  - 27 from the defaults: 14 units, 4 conversions and 9 rates;
  - 1 `role.permissions_granted` on its Admin role, for the new `taxes.view` and `units.view`.
- **Pages and permissions.** The Units and Tax rates pages are under a new Masters menu group, in English and Hindi.
  - New permissions `units.view` and `taxes.view`, held by Manager, Accountant and Inventory staff in new businesses.
  - Changes need `units.manage` or `taxes.manage` held for the whole business.

### Changed (PR-11a)

- Tenants → Owner invitations and People → Invitations: the column header "Link" is now "Status date".
- ADR 0025 amended: the invoice link column and issuing numbers on save move to the first invoice PR, and the GST state list is now a table.

### Changed (interface polish, ADR 0019 amendment)

- The platform dashboard links to Tenants. It no longer says tenant management is still to come; only system health is.
- Platform defaults:
  - the e-invoicing threshold is typed and shown in whole rupees with Indian grouping (5,00,00,000) and still stored as integer paise. The server refuses part-rupees;
  - the button says "Save", and is linked to its setting for screen readers.
- Owner and member invitations say what happened to the link and when: "Accepted on …", "Revoked on …", "Expired on …" or "Expires on …".
- Every date is unambiguous, for example "4 Dec 2026, 7:07 pm", never 4/12/2026. It's formatted only by `lib/dates.ts`, and `DateFormatsTest` enforces this.
- Support access history, on both the owner's page and the platform page, says who ended each session or why it ran out, using the same words as the end-of-session message. An unanswered request says so.

### Fixed (support access, ADR 0024 amendment)

- When a support session ends or expires, the Super Admin goes to the business's platform support page, which shows why: ended by someone at the business (named), ended by the Super Admin, its time ran out, or the business is no longer active. Before, they went to the business picker.
- Client-side (Inertia) navigation after the end now does a full page load (409 with `X-Inertia-Location`). Before, it left the old page and its banner in place.
- The platform support page no longer shows **Switch business (current: …)** in the sidebar. Its prop is now `business`, so it no longer replaces the shared `tenant` prop.

### Added

- Refused actions in support mode are recorded as `support.denied`, with the method, route and permission but never the body. The owner's session summary counts them.
- `INVITATION_TTL_HOURS` is checked at boot: a whole number of hours from 1 to 168 (ADR 0020 amendment).

### Changed

- ADR 0020 is Accepted, amended: the invitation link lifetime stays a platform security limit in `.env`, deliberately not a business setting.

### Security (issued document numbers, ADR 0025 amendment)

- Issued document numbers can't be changed:
  - the runtime user loses UPDATE on `document_numbers`;
  - a new table-owner trigger, `document_numbers_immutable`, refuses any change to an issued number's identity, even while cPanel has re-granted everything. It is pinned in the privilege matrix and trigger allowlist.
- A unit test covers `DocumentNumbering::issue()` refusing to run outside a transaction.

### Changed

- ADRs 0019, 0021, 0022, 0023, 0024 and 0025 (with its numbering amendment) are Accepted. ADR 0020 stays Proposed: its invitation link lifetime was to move into the settings framework, which hasn't happened.
- CLAUDE.md and the deploy runbook say the privilege repair runs every 5 minutes, as ADR 0021 decided, not hourly.

### Security (dependencies)

- WebAuthn libraries, lock file only (advisories published 4–5 December 2026):
  - spomky-labs/pki-framework 1.6.3 → 1.6.4 (ASN.1 and PEM parsing CPU cost, certificate policy, signature policy);
  - spomky-labs/cbor-php 3.4.2 → 3.4.3 (memory exhaustion in `decode()`);
  - web-auth/webauthn-lib 5.3.17 → 5.3.18 (x5c as a CBOR map bypassing attestation chain validation).

### Added (PR-10: settings, ADR 0025)

- **Settings framework.**
  - Definitions in `config/settings.php`: type, default, levels, permission, label.
  - Values per business, company, branch or counter (`setting_values`), plus Super Admin platform defaults (`platform_settings`).
  - One resolver per request: two queries, then counter → branch → company → business → platform → default.
  - Every change and reset is audited with its old and new value.
- **Business Settings page:** each level's settings, where each value comes from, set here, and reset to the level above. **Platform defaults** page for Super Admins.
- **Setup wizard skeleton:**
  - business profile (creates the main company and its first branch);
  - invoice number format with a live preview;
  - printer and first-items placeholders.
  - A dashboard prompt shows until it's done.
- **Invoice number formats** (`{FY}`, `{FY:-}`, `{BR}`, `{CTR}`, `{SEQ:n}`) are checked against CGST Rule 46: at most 16 characters, allowed characters only, and no two counters able to issue the same number.
- **Document numbering** (`DocumentNumbering`, ADR 0025 amendment):
  - consecutive numbers per company, document type and financial year, starting again on 1 April;
  - the database enforces CGST Rule 46: `document_numbers` is unique per company and year, `varchar(16)`, and a CHECK allows only letters, digits, `-` and `/`;
  - issued numbers and series are never deleted.
- The Settings page and the setup wizard flag a format that is too long or uses another character as you type, and disable Save.
- **Counter codes** (up to 4 letters or digits), numbered C1, C2, … across a company; existing counters are backfilled.
- **GSTIN check character** (mod 36) on new and changed GSTINs. `companies:gstin-report` lists stored ones that fail.
- First settings: display name, series format, rounding, payment modes, receipt paper, e-invoicing threshold, setup progress.

### Security (dependencies)

- minimatch 11.0.9 → 11.0.10 (GHSA-3924-r96c-gp9w, low; a dev dependency of ESLint). Lock file only.

### Added (PR-09c: Super Admin support access, ADR 0024)

- **Super Admin side.** From the Tenants page, a Super Admin asks a business for support access, with a reason and a length (60 minutes by default, 240 at most).
  - One open request per business at a time, and at most 3 a day.
  - Requests not approved within 24 hours expire.
- **Owner approval.** The business's owner approves or denies on the new **Support access** page, after a password confirmation. Any Admin with the new permission `support.view` can see sessions and end them.
- **Entering.** Entering the business, and asking for write access, each need a fresh password and authenticator-code step-up. It lasts 5 minutes and works once.
- **What support mode allows.**
  - Read-only by default: `*.view` and `reports.*`, never exports, downloads or `support.*`.
  - Write access is a separate, shorter approval, limited to `support.write_permissions`, which is empty until settings and masters exist.
- **Recording.** Every request in support mode is written to the business's audit chain first. The Support access page shows each session's pages viewed and changes made, and links to its full trail.
- **Notices to the owner:** when support access is requested, when support enters, when write access is requested, approved or first used, and when the session ends or expires.
- **Banners.**
  - The Super Admin sees a banner on every page: read-only or write, when it ends, ask for write access, leave, end.
  - The business's Admins see when support is working there (deferred prop).
  - The colours come from new `--warning` tokens, which pass AA.
- `support:expire` runs every minute.
- The Tenants list shows each business's support status (pending, or active until a time), read only from the platform audit chain.
- **Process:** a PR template, `CODEOWNERS`, and a CI job that fails a pull request changing `config/support.php` unless its description gives a `Support write access:` reason.

### Security (PR-09c)

- **Read-only backstop.** Without write access, support-mode requests run with the database session READ ONLY, set after the access entry is written and reset in `finally`. Tests prove the order, the reset, and the database's refusal.
- **Tables.** `support_sessions` and `support_elevations` are never deleted. A new index on `audit_log (tenant_id, actor_type, actor_id, occurred_at)` serves the session trail.

### Changed (notices bell)

- The bell's unread count is a deferred prop, loaded after the page, so its query is never on a page's critical path. It is renamed `noticeBell`: on the Notices page, the page's own `notices` list hid the count.

### Changed (PR-09b follow-up, ADR 0023 amendment)

- Only an explicit counter role (Cashier, or a custom counter-scoped role) for that counter or its branch opens a counter, Admins and Managers included. Once in, the session carries the counter permissions of every role that applies there.

### Added (PR-09b follow-up)

- **In-app notices:** a tenant-scoped `notices` table, a bell with the unread count in the header, and a Notices page (own notices only). Notices older than 90 days are pruned nightly.
- **Lockout alert:** a cashier's 3rd PIN lock within 24 hours notifies every Admin of the business and is audited, once per 24 hours.
- An index on `audit_log (tenant_id, subject_id, occurred_at)`.

### Added (PR-09b: cashier PIN, ADR 0023)

- **Cashiers at counters.** The Cashier role can be given at a whole branch or at one counter. A counter assignment covers that counter only. People and Invitations offer it.
- **Counter PIN on the People page.**
  - Set, reset and unlock a cashier's PIN. The temporary PIN is shown once, lasts 24 hours and must be changed at first use.
  - **Reset all PINs** needs a password confirmation and a reason, and gives a printable list with a "destroy after use" note.
- **Counter API** (`/api/v1/counter`):
  - lists who may sign in at this counter;
  - PIN sign-in opens a session bound to the device, with only counter permissions, ended after 5 idle minutes or 12 hours;
  - change PIN; sign out.
- **PIN rules:** 6 to 8 digits; no repeated digits, runs, repeated patterns, common PINs, dates or the branch code; none of the last 3 PINs.
- **Devices** report where they keep their keys (TPM or software), and the Devices page shows it.
- `pins:pepper-check` runs in every deploy before activation; `pins:pepper-status` shows PINs per pepper version.

### Security (PR-09b)

- **PIN hashing.** PINs are hashed as bcrypt over the hex HMAC-SHA256 of the PIN under a versioned pepper kept only in `.env`, bound to the membership.
  - Hashes are moved to the current pepper at the next sign-in.
  - A lost or changed pepper stops the deploy. A missing one fails `/up`.
- **One answer for every refusal.** Every refusal before the PIN matches gives the same answer and takes the same time.
- **Lockouts.** 5 wrong PINs lock the cashier for 5 minutes, doubling up to an hour, until an Admin unlocks them. 10 failures on a device pause its PIN entry for 15 minutes.
- **Sessions end** when the PIN is reset, the role is removed, the person is deactivated, or the device is revoked.
- **`device_enrolments` contract step (ADR 0022 amendment).** The runtime user keeps only INSERT, and `guard_delete` is added.
- `cashier_pins` and `pin_peppers` are never deleted.
### Security (PR-09a follow-up, ADR 0022 amendment)

- Device sign-up codes are read and used up only through two owner-owned SECURITY DEFINER functions, so the runtime user won't need to list other businesses' codes. The runtime user's SELECT, UPDATE and DELETE on `device_enrolments` are revoked in the next release (expand/contract).
- Codes are hashed with HMAC-SHA256 under the application key instead of plain SHA-256. Sign-up attempts are also capped at 300 an hour across all addresses.
- Used and expired sign-up codes are kept for the record; `devices:prune` deletes only expired tokens.

### Added (PR-09a: counters and devices, ADR 0022)

- **Counters and devices** page (`devices.manage`, checked at each branch):
  - add, rename and archive counters;
  - create a one-time sign-up code for a counter, shown once;
  - approve a waiting device by typing the first 4 characters of the key code the PC shows, or reject it;
  - revoke an approved device at once, with a reason. Last seen, app version and who approved it are shown.
- **Device API v1** (`/api/v1`): sign-up with the code and the device's ECDSA P-256 public key; a challenge signed with the device's key gets a token that lasts an hour; `GET /api/v1/device` returns the device and its offline lease (7 days).
- `devices:prune` runs nightly and deletes expired tokens and sign-up codes.
- Laravel Sanctum 4.5 (TDR-9), for token hashing, abilities and expiry only. Its cookie-based SPA sign-in and CSRF-cookie route are off.

### Security (PR-09a)

- Device tokens are stored as SHA-256, last an hour, and are issued only to a device that signs a one-use, 60-second challenge with its registered key. Revoking deletes them in the same transaction.
- Before a device proves its key, every refusal is the same, so a probe can't tell a wrong code, an unknown device or a bad signature apart. Sign-up and token requests are rate-limited per IP and per device.
- `counters` and `devices` are never deleted: `guard_delete` and no DELETE for the runtime user.

### Added (PR-07c: people and roles, ADR 0018 amendment)

- **People** page: everyone in the business with their roles and where each applies. Give a role (with the company or branch it needs), remove a role, and remove or restore access with a reason. Controls appear only where you may manage that person, and the server checks again on every change.
- **Role editor:** create a custom role, change permissions and limits, and archive a custom role.
  - Permissions you don't hold for the whole business can't be ticked.
  - Limits show your own as the ceiling, and are entered in % and ₹ but stored as basis points and paise without floats.
  - The Admin role stays not editable.

### Changed

- Every hierarchy refusal and user-facing service message is translated. It names permissions by their description, and limits by their label ("Maximum discount"). The Invitations page shows the real reason.
- `config/permissions.php` gains limit labels and permission group headings. `permissions:sync` refuses a catalogue with a group that has no heading.

### Security (database guards, ADR 0021)

- **Table-owner triggers that cPanel's grant synchronisation can't undo:**
  - `guard_truncate` on every table refuses TRUNCATE unless the caller owns the table;
  - `guard_delete` on users, tenants, memberships, roles, permissions and both invitation tables refuses DELETE the same way.
  - New tables get them through `TenantSchema` or `TableGuards::protect()`.
- **`db:privileges:check` covers more.** It now also fails on:
  - functions owned by the runtime user;
  - any relation or function not owned by the owner role;
  - triggers outside the pinned allowlist;
  - tables missing their guards.

  `--repair` drops unknown triggers too.
- The check runs **every 5 minutes** instead of hourly. cPanel re-grants at 01:00, 07:00 and 19:00 UTC.

### Added (PR-07b: invitations, ADR 0020)

- **Owner invitations.** A Super Admin invites the owner of a new business from Platform → Tenants. Accepting creates the business, its system roles and the owner (Admin) in one transaction, so unaccepted invitations leave no empty tenants.
- **Member invitations.** People with `users.manage` invite someone into the business with one role, for the whole business, a company or a branch, from People and access → Invitations. Each invitation is checked like giving the role (ADR 0018), when sent and again when accepted.
- **Links** are signed, expire after 72 hours (`INVITATION_TTL_HOURS`), work once, and are bound to the invited email address.
  - Tokens are stored only as SHA-256 hashes, and are created inside the send job, so they never reach the queue table or the audit log.
  - Sending again issues a new link and kills the old one. Invitations can be revoked.
- **Acceptance page.** Someone new sets a name and password (the email counts as verified). Someone with an account signs in and comes back. Someone signed in as another address is refused. If acceptance fails, no account is kept.
- **Records.** `tenant_invitations` (platform) and `member_invitations` (tenant, row-level security), with no DELETE for the runtime user. Every step is audited.
- Invitation email in English or Hindi.

### Changed (lucide-react 1.x, accessible names)

- `lucide-react` 0.475.0 → 1.82.0 (from Dependabot #21). No icon imports needed renaming: every name we use, including old aliases such as `Loader2Icon` and `MoreHorizontal`, still exists. Icons are now `aria-hidden` unless given an accessible name.
- New ESLint rule `local/no-icon-only-control` (in `eslint.config.js`; no new package) fails CI on a button or link whose only content is lucide icons and has no text, `sr-only` text, `aria-label` or `title`. jsx-a11y's own rule can't detect this.
- **Switch business** is named on the link itself ("Switch business (current: …)"), so it keeps a name with the sidebar collapsed to icons. `AccessibleNamesTest` pins it and the rule.

### Security

- Fortify's `GET /user/two-factor-recovery-codes` route is removed. That URL now answers 404 to everyone, signed in or not, password confirmed or not; it used to answer 423 or 404 depending on the session. Only regenerating (POST) remains. `RecoveryCodesTest` pins it.

### Added (security audit, ADR 0013 amendment)

- Daily **Security audit** workflow (06:00 IST, or by hand). It runs `composer audit` and `npm audit` on `main`, opens one `security-advisory` issue when an advisory appears, updates it only when the findings change, and closes it when the audits are clean. It is the only workflow with `issues: write`.
- Rule: when an advisory blocks `main`, the fix PR merges first. This is recorded in ADR 0013 and the deploy runbook.

### Security

- `cross-spawn` 7.0.6 → 7.1.2 (GHSA-ghv9-86vm-4v8m, critical: command injection on Windows when spawning batch files). It is used only by ESLint, a development tool, and the change touches the lock file only.

### Changed (dependency policy)

- Dependabot no longer proposes `@types/node` majors (kept in step with the Node we run) or TypeScript majors (until typescript-eslint supports 7). The reasons and revisit triggers are in the ADR 0008 amendment.

### Fixed (i18n follow-ups, ADR 0019)

- `<html lang>` now changes as soon as the language is switched, not only after a reload.
- Labels a screen reader or tooltip reads are translated:
  - "Toggle sidebar", the breadcrumb label, "More", "Close", "Loading", the mobile menu's title;
  - the notifications region, which sonner announced as "Notifications alt+T". The toaster now sits in the layouts so it can translate its label.
- `TranslationsTest` fails on any literal `aria-label`, `title`, `placeholder` or `alt`, `sr-only` text, or dialog title in the front end.
- The Hindi follows a new glossary (`docs/i18n/glossary.md`) of everyday retail words, applied to 34 strings:
  - सप्लायर, प्राइस लिस्ट, एडजस्ट, ट्रांसफ़र, अकाउंटेंट, लेजर;
  - टू-फ़ैक्टर साइन-इन, वेरिफ़ाई;
  - व्यवसाय instead of टेनेंट.

### Security (recovery codes, ADR 0017 amendment)

- **Recovery codes are shown once.** The Security page fetched and displayed every recovery code on load. It no longer does: Fortify's `GET /user/two-factor-recovery-codes` returns 404.
  - Codes appear only on the page view right after two-factor sign-in is confirmed or the codes are regenerated, and are gone after navigating away. A "Copy all codes" button is provided.
  - **Regenerate** needs a password confirmation from the last 5 minutes.
  - `user.recovery_codes_regenerated` and `user.recovery_codes_shown` are audited.
  - The confirm-password page shows why it was opened.
- The two-factor setup's own error messages are translated.

### Fixed (deploy health check, ADR 0013 amendment)

- **Random red deploys.** The host's firewall can greylist GitHub runner IPs before LiteSpeed, so the runner's `/up` check failed and rolled back healthy releases (deploy #13).
  - The gating check now runs on the server over SSH (`remote.sh health`): `curl --resolve <host>:443:127.0.0.1`, with the public IP as a fallback when the loopback gives no answer. It must see status ok, the release SHA and database ok.
  - The check from the runner only warns. The job summary shows its HTTP code, content type and first 200 bytes of the body.
- Both checks log the HTTP code and a body snippet for every failed attempt. Neither needs `jq`.
- `deploy/tests/health-test.sh` covers the gate, the fallback, old-release and database failures, and "public blocked, server ok", which succeeds with a warning. The rollback workflow uses the same gate.

### Fixed (after PR-08)

- **Hindi never showed in production.** The release archive left out `lang/`, so every string fell back to English. Fixed with three changes:
  - `deploy/package.sh` is now the single definition of a release, used by the deploy workflow and CI through `.github/actions/build-release`, and it includes `lang/`;
  - a new CI job, "Release package", builds the archive exactly as deploy does, unpacks it, checks the required paths, boots it, and asserts Hindi resolves from `lang/hi.json` and `lang/hi/*.php`, along with the Vite manifest, routes and the permission catalogue;
  - `remote.sh prepare` refuses to activate a release missing `lang/hi`, the built assets or any other required path (`remote.sh verify-release`).
- Command palette: every open starts with an empty search. Previously a query survived a theme action and the next search appended to it.
- Language switching from the palette and the language buttons shares one helper (`switchLocale`), which re-renders with the new translations straight away.

### Added (PR-08: panel shells, UI and languages, ADR 0019)

- Admin shell inside a business and platform shell for Super Admins. The sidebar is built on the server and filtered by permission, with the business name and **Switch business**.
- Tenant picker and per-session business:
  - the business is re-checked on every request;
  - it is chosen automatically when the user belongs to only one;
  - switching gives a new session ID.
- The picker reads `public.platform_user_tenants()`, a SECURITY DEFINER function over a trigger-kept `user_tenant_directory` table. The runtime user has no rights on that table, and the `memberships` policy is not widened.
- Hindi and English for every screen, saved per user (`users.locale`) and per session for guests.
  - The language switcher is on the sign-in pages, the welcome page and Appearance settings.
  - Validation and sign-in messages are in Hindi too.
  - `TranslationsTest` fails on any untranslated string.
- Ctrl+K command palette: navigation, switch business, settings, theme and language.
- A skip link on every app page.
- Read-only **Roles** page, with the Admin role shown as "System, not editable".
- Empty states for a new business, the platform, and users with no business yet.
- Design tokens and `EmptyState` in `packages/ui`. `DesignTokensContrastTest` checks WCAG AA in light and dark.

### Changed

- Corrected token contrast: dark sidebar primary text (was 1:1), light muted text, focus rings and form-field borders now meet AA. Status messages use darker greens.
- The password-visibility toggle can be reached by keyboard. Appearance buttons announce which one is selected.
- The welcome page is now a short product page with no sign-up. The kit's unused header layout, card and split sign-in layouts, nav footer and navigation-menu component are removed.
- Pages receive only the user fields the shell needs, not the whole user record.
- The Security page shows why the user was sent there (for example, "Set up two-factor sign-in to continue.").

### Added (PR-07: roles and permissions, ADR 0018)

- Permission catalogue in `config/permissions.php`, copied to the `permissions` table by `php artisan permissions:sync`. The sync is idempotent and retires removed keys rather than deleting them. It runs in CI and on every deploy before activation.
- Tenant tables `roles`, `role_permissions`, `memberships` and `membership_roles`, with forced row-level security.
- System roles installed in every tenant: Admin (L2), Manager, Accountant and Inventory staff (L3), and Cashier (L4).
- Custom roles at level 3 or 4, scoped to a company or a branch.
- Role limits: discount in basis points, edit window, return limit in paise, cost visibility.
- `TenantAccess` and `Gate::before`: catalogue permissions are answered from the user's roles in the current tenant, limited to the company or branch where each role applies.
- `Hierarchy`, `RoleService` and `MembershipService`: you manage only lower levels; the owner alone manages other Admins; you grant only what you hold, where you hold it, and no wider limits. Every change is audited in the tenant chain. A Super Admin can transfer ownership.
- Two-factor sign-in is now also required inside a tenant for roles that need it (Admin and Accountant by default).
- `UserAdministration` for Super Admins: deactivate and reactivate users, grant and revoke Super Admin, each with a reason, audited. The last active Super Admin can't be deactivated or demoted.
- `RouteAuthorizationTest`: every route must be public, self-service (`App\Http\RouteAccess`) or behind `can:`.

### Changed

- Users are deactivated, never deleted. The **Delete account** section, its route (`DELETE /settings/profile`), controller method and request class are removed. `User::delete()` throws.
- The runtime database user no longer has DELETE on `users`, `memberships`, `roles` or `permissions`.
- A deactivated user can't sign in, gets the same error as a wrong password, and loses existing sessions at once.
- Removed the starter kit's **Repository** and **Documentation** links from the sidebar and header.
- The private disk's `/storage/{path}` download and upload routes are switched off (`serve => false`); nothing used them.

### Fixed

- Security: Symfony components updated from 8.1.10/8.1.11 to 8.1.12 (lock file only): http-kernel, routing, mailer, serializer, and their dependencies http-foundation, mime and var-dumper. The update clears seven advisories published on 26 Nov 2026 (CVE-2026-133743, -133746, -133751, -133752, -133754, -133755, -133761) that failed `composer audit`.
- **Privilege hole on the cPanel host (ADR 0016):** the runtime user inherited ALL, including TRUNCATE (which ignores row-level security), from cPanel's per-database group role. `php artisan db:privileges:enforce` revokes the group role's grants on every deploy; `php artisan db:privileges:check` compares the runtime user's effective rights with the pinned matrix, stops a deploy before activation, and runs hourly with `--repair` (CRITICAL log and platform audit entries). CI reproduces the cPanel group role and its grants.
- `deploy/remote.sh` no longer uses process substitution, which needs `/dev/fd`, and CageFS on the host has none. Pruning failed in the first deploy for this reason. CI now also runs the deploy-script tests without `/dev/fd`, and a static check rejects `<(...)` and `>(...)`.

### Added

- Authentication and security baseline (ADR 0017, ASVS Level 2 mapping in `docs/security/asvs-l2.md`): passwords of 12–128 characters, breach-checked, no composition rules, in every environment; sign-in limits per email and IP and per email from any IP, with audited lockouts; no "remember me"; 30-minute idle and 12-hour absolute session limits; two-factor sign-in required for Super Admins; Content-Security-Policy with a script nonce, HSTS and the other security headers on every response.
- Sign-in, sign-out, failed sign-in, lockout and every change to a user recorded in the platform audit chain.
- `php artisan platform:create-super-admin` for the first Super Admin.
- Append-only audit log with a per-tenant SHA-256 hash chain (ADR 0015): `audit_log` (forced row-level security) and `platform_audit_log`; `AuditLogger` and `PlatformAuditLogger`; runtime user limited to SELECT and INSERT, and a trigger that rejects UPDATE, DELETE and TRUNCATE even for the owner; `php artisan audit:verify`, with nightly anchors of each tenant chain in the platform chain.
- `TenantService`: the audited path for creating, renaming, suspending and reactivating tenants.
- `RuntimePrivilegesTest`, which pins the runtime user's rights on every table and checks every `SECURITY DEFINER` function.
- Tenancy with PostgreSQL row-level security (ADR 0014): stancl/tenancy v3.10 in single-database mode, registered by our own provider (its multi-database commands and `/tenancy/assets` route are kept out); `TenantContext`, whose `run()` always restores the previous tenant; `app.tenant_id` set on every open and every new connection; a RESTRICTIVE tenant policy with FORCE on every tenant table; `TenantSchema` for tenant tables, composite tenant foreign keys and tenant-leading unique keys; tenant carried into queued jobs.
- Tables `tenants` (platform), `companies` (GSTIN format and state checks, unique per tenant), `branches`, `godowns` and `financial_years` (1 April to 31 March only, with `books_begin_on` inside the year; postings before it are rejected). GSTINs are optional and stored trimmed and in upper case.
- Cross-tenant tests on PostgreSQL 10.23 as the runtime role, an architecture test for every tenant table, and an `RLS benchmark` workflow (validation V5).
- Host checks H5 and H7 recorded as done (`docs/runbooks/phase0-host-checks.md`). Only H2, the database tunnel for local development, remains.
- `php artisan ops:queue-probe` queues an `App\Jobs\QueueProbe` job that logs "H7 queue probe processed" with the probe ID and how long it waited. It replaces the `tinker` closure probe in deploy runbook §1.7, which could not be serialised.
- Deploy runbook: a queue probe for host check H7.
- Repository skeleton: `CLAUDE.md` standing rules, `.editorconfig`, `.gitattributes`, `.gitignore`, Dependabot configuration, and VS Code settings that use PHP 8.4 in this workspace only.
- Architecture decision records 0001–0009 for the interim hosting profile, runtime drivers, role hierarchy, milestone 1 scope, database users, identity model, packages, and PHP version.
- Runbooks for local development and the Phase 0 host checks, an SSH tunnel script for PowerShell and Bash, and a read-only database diagnostic script.

- Laravel 13 application in `/server`, from the official React starter kit (Inertia 3, React 19, TypeScript, Tailwind 4, shadcn/ui, Fortify with TOTP two-factor, Wayfinder). Passkeys and the kit's setup tooling are removed (ADR 0010).
- npm workspaces at the root, with a shared `@local-pos/ui` package that provides `cn()`.
- Two database connections: `pgsql` (runtime user) and `pgsql_owner` (migrations only). A first migration grants the runtime user data access to every table the owner creates.
- Session settings on every PostgreSQL connection: statement timeout, idle-in-transaction timeout and UTC time zone, plus a search path pinned to `public`.
- `GET /up` health check reporting the served release SHA and database status, without starting a session.
- CI workflow: Pint, Larastan level 8, Pest on PostgreSQL 10.23 as the runtime role, TypeScript, ESLint 10, Vite build, `composer audit` and `npm audit`.
- Tests for the runtime role's rights, session settings, blocked destructive commands, the health check, and an `assertMaxQueries()` helper for catching N+1 queries.

- Prettier with the Tailwind class-sorting plugin, `npm run format` and `npm run format:check`, checked in CI (ADR 0011).

- Release deployment (ADR 0013): a `Deploy` workflow (after CI on `main`, or by hand), a `Rollback` workflow, `deploy/remote.sh` (prepare, activate, rollback, prune, status), a health check by release SHA with automatic rollback, and a PHP guard (8.3 minimum plus the release's own platform check). The scripts are tested and checked with ShellCheck in CI.
- Scheduled queue worker: every minute, stopping when the queue is empty or after 50 s, without overlapping.
- `docs/runbooks/deploy.md`: first-time setup, deploy, rollback, deploy-key rotation, restore from backup, troubleshooting.

### Removed

- Public registration: the page, the `CreateNewUser` action, and the "Register" and "Sign up" links. Tenants are invite-only (ADR 0012).

### Changed

- User IDs are UUIDv7 (`users.id`, `sessions.user_id`), and email addresses are unique regardless of case.
- The runtime user can only read `tenants`; tenants are written through two `SECURITY DEFINER` functions, and are never deleted (ADR 0015).
- Polymorphic model types use an enforced morph map (`tenant`, `company`, …).
- Destructive database commands are blocked unless `DB_ALLOW_DESTRUCTIVE_COMMANDS=true`, in every environment, not only production.
- Login and registration forms no longer use positive `tabIndex` values.
- Moved the architecture document to `docs/architecture.md` and the build brief to `docs/build-brief.md`. Their content is unchanged.
