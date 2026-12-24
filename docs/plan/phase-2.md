# Local POS: Phase 2 plan (counter release)

Approved 22 Dec 2026 by Nitin. Copied from the planning doc and kept current in this repository: each PR updates its row's status below.

## Summary

Phase 2 ships the counter: a Windows app that bills with or without internet, prints on thermal printers, numbers its own GST invoices, and syncs every bill to the cloud exactly once. Before the app, an online-only web counter in the back office lets billing be tested on staging while the hardware is arranged. The plan has 21 small PRs in four tracks:

- **Server (S0–S8):** sales invoices and their tax, device-issued invoice numbers, posting sales, returns, shifts, then the sync API.
- **Web counter (W1, W2a, W2b):** an online-only counter at `/counter` in the back office: W2a saves and prints right after S3, and W2b takes returns after S4. Its billing screen is built as shared components in `packages/ui`, which the Tauri app then reuses (ADR 0035).
- **Spike (C0):** Tauri printing and web view on your low-end PC. It runs as soon as the hardware is here, and decides Tauri or Electron before any app code.
- **App (A1–A9):** the counter itself, in order: shell, sign-in, local data, billing (on W1’s components), printing, offline sync, returns, shifts, then release.

Phase 2 is done when NFR-1, NFR-2, NFR-6 and NFR-8 pass on the reference PC (§14). Nothing on the counter starts until you approve this plan.

Three things gate the work. The CA questions have provisional answers (yours, 22 Dec 2026, recorded in ADRs 0030, 0031, 0032 and 0035), so S3 goes ahead; a practising CA must confirm them before any real shop bills. The hardware must arrive before C0. And the decisions below need your answers, the payment modes and printers first.

Notes for later phases, from the CA answers: Phase 7's combined report per PAN eliminates stock transfers between the PAN's GSTINs (ADR 0031); a year-end write-down to net realisable value (#121) and the DPDP erasure of contact details (#122, Phase 3/4, before 13 May 2027) are in the backlog. E-way bills for delivered goods over ₹50,000 are out of scope for the counter.

## What the architecture and brief require

§14 scopes Phase 2 as: the Tauri app, encrypted SQLite, the billing screen, printing, barcode, per-counter invoice series, outbox sync and returns. The Phase 2 features are BIL-01 to BIL-11 (BIL-11, credit sales, is a Should), GST-03 (tax by place of supply) and CRM-01 (customers captured at billing). ADM-04 and ADM-05 are already built.

| Requirement | Acceptance criterion (architecture §5) | How Phase 2 proves it |
| --- | --- | --- |
| NFR-1 Offline billing | With the network off, the counter creates, prints and stores bills; after reconnection every bill reaches the cloud exactly once | A6’s scripted test on the reference PC: unplug, bill, print, kill the app during a push, reconnect. Every bill is posted once, checked by count and totals. |
| NFR-2 Counter speed | Bill saved and sent to the printer in under 1 s; item lookup under 50 ms, on the lowest supported PC | Timed on your low-end PC: lookup in A3, save and print in A5, with a realistic item count (20,000 variants). |
| NFR-6 GST invoice numbering | Consecutive, at most 16 characters, unique in the financial year | S2’s database checks on device-issued numbers, plus a gap report. A5 numbers offline from the counter’s own series. The web counter’s numbers are issued by the server (W2a). |
| NFR-8 Usability | A sale completed with keyboard and scanner only; Hindi and English | W1’s and A4’s keyboard-only paths and axe checks, a scanner-only sale in the release test, and the Hindi reviewed by a native speaker. |

The brief adds: scan, pay, print in three moves; a cashier sees only billing; every screen in Hindi and English; PIN sign-in only on a registered device. Much of the server contract already exists:

- device sign-up, signed challenges and the 7-day offline lease (ADR 0022);
- cashier PINs and their offline rules (ADR 0023);
- the flat settings map for counters: series format, rounding, payment modes and paper (ADR 0025);
- per-counter numbering under Rule 46 (`DocumentNumbering`, `SeriesCheck`);
- a pure price resolver with shared fixtures, so the counter can run the same rules (ADR 0030);
- tax by document date, with price slabs (ADR 0026).

## Order of work

The server goes first, one PR at a time, as now. The web counter comes before A1, so billing can be tested on staging while the hardware for C0 is arranged. C0 runs whenever the hardware arrives and must finish before A1. The app PRs start once S6 (pull) is merged; A6 needs S7 (push). Each PR comes with its ADR where it decides something, its Hindi, tests and CHANGELOG entry.

From S3 on (Nitin, 22 Dec 2026):

1. Three small PRs, one at a time: the bill of supply series (`billing.bill_of_supply_series_format`, default `{CTR}/B{FY}/{SEQ:4}`); the "Signatory name" setting; the apparel and footwear band warning on the item form (ADR 0030 amendment of 22 Dec 2026).
2. W2a: saving and printing at the web counter.
3. S4 (returns and credit notes), then W2b (returns at the web counter), then S5, S8 and S7b.

### Status

| PR | Status |
| --- | --- |
| S0 | Done: #105 |
| S1 | Done: #106, #107 |
| S2 | Done: #109 (ADR 0037) |
| S3 | Done: #124 (ADR 0040): sales posted with their payments and cost; stock coming in below zero corrects the cost of sales |
| Bill of supply series | Done: #125 (ADR 0035 §11) |
| Signatory name | Done: #126 (ADR 0035 §11) |
| Band warning | Done: #127 (ADR 0030 amendment of 22 Dec 2026) |
| W2a-1 | Done: #128 (ADR 0035 §13): saving, numbering, posting, payments with the UPI QR, receipts |
| W2a-2 | Done: #129 (ADR 0035 §14): the customer picker, credit limits, the B2B rules, HSN length, Rule 46(f), the A4 and A5 copies |
| W2a-2 staging findings | Done: #130 (ADR 0035 §15): the A5 copy's width, the place of supply by the recorded state, Clear the bill, the over-credit-limit notice |
| S4 | Done (#131, ADR 0041): credit notes with shares by running total, the s.34(2) cutoff and the annual return's date, refunds by mode and return limits, stock back at the sale's cost, exchanges; server only |
| S5 | In two parts (ADR 0042). S5-1 merged: the model, billing only in an open shift, open, handover, safe moves, the blind count, close, approval and posting the difference, cleared bills, the long-open notice. S5-2 in review (ADR 0042 amendment): the X and Z reports, the Shifts page, posted pay-outs and pay-ins, the cash limits from the Income-tax Act |
| S8 | Done: #137 and #138 (ADR 0043): lists of bills and credit notes per branch with filters and review flags, the bill and credit note views, reprints at A4, A5, 80 and 58 mm marked by Rule 48 and counted in the audit log, the shop's details saved on each document. "Figures that differ" came with S7b-1 |
| S6 | Done: #110 (ADR 0038) |
| S7 | In two parts (ADR 0039). S7a done (#111): signed batches, the per-device sequence, bills stored and numbered on receipt, the quarantine, PIN events, counter-created customers and the Devices page; then `accepted_through` on every push and pull, and the trial balance's notice of counter bills not yet posted. S7b in three PRs (ADR 0044): S7b-1 done (#139): counter bills posted as printed, figures that differ flagged against a company tolerance, holds an Admin accepts or rejects, `cashier_id` on documents, and the staging test device; S7b-2 in review: credit notes and exchanges posted as printed, waiting for and held with their bill, GST not reduced after the cutoff, an exchange as one entry; S7b-3 shift closes and cash moves |
| W1 | Done: #113 (ADR 0035 §8), with the fixes from the staging tests in a second PR (ADR 0035 §9) |
| W2b | In two parts. W2b-1 done (#132, ADR 0041 amendment of 23 Dec 2026): find the bill by number, choose what comes back, a preview that writes nothing, refund by mode with each cap and the return limit shown, ticks for UPI and card refunds, the credit note printed at 80 and 58 mm and in A4 and A5. W2b-2 done (#133, ADR 0041 amendment): exchanges with one balance panel, one save and one print job, and the W2b-1 fixes |
| S5, S8 | After W2b, in that order |
| C0 | Waiting for the hardware |
| A1–A9 | Not started |

| PR | Scope | Exit criteria | Needs first |
| --- | --- | --- | --- |
| **S0** Phase 1 tidy-up | Contract steps: `stock_move_count` NOT NULL, drop `roles.requires_two_factor`. You run the Rollback workflow once on staging. | Both migrations live; the rollback recorded in the deploy runbook | — |
| **S1** Sales invoice and its tax | `sales_invoices` and lines (tenant tables). Place of supply, CGST and SGST or IGST, slab rates after discount, line and bill discounts within the role’s limit, round-off. The calculator works from the same JSON fixtures that the counter’s TypeScript calculator will use. For a business that e-invoicing applies to, a B2B bill is refused with a clear message (ADR 0026’s check), because IRNs come in Phase 5. | The fixture suite passes in Pest, and later the same file in Vitest. Tax resolved by document date. No floats. A B2B bill is refused for a business over the e-invoicing limit. | S0 |
| **S2** Device-issued invoice numbers | Each counter owns its series for the year, for invoices and for credit notes. The server records a number the device issued (`DocumentNumbering::record`), checks it is the next for that counter, refuses duplicates, and reports gaps. A new ADR amends the standing “issue only through `issue()`” rule for device counters; web counters keep issue() (W2a). | Database tests: consecutive, at most 16 characters, unique per year across the company’s counters; gaps listed with their counter | S1 |
| **S3** Posting a sale | A rule in the Posting Service: payments (cash, UPI and card clearing, or Customers for credit), Sales, output GST and Round-off. Each sale moves its cost from Stock to Cost of goods sold (a new system account), at weighted average. Posting the same invoice ID again returns the first voucher. A bill dated in a locked period is never refused: it posts on the first open day, marked reported late (the reversal rule), and is flagged for review. | Every sale balances in property tests; stock value and move count hold; a credit sale names its party; a bill dated in a locked period posts on the first open day, reported late and flagged (tested) | S2, CA answers (provisional, 22 Dec 2026) |
| **S4** Returns and exchanges | A credit note against the original invoice, partial quantities allowed, never more than was sold over all returns. Stock comes back at the sale’s own cost, and refunds go by mode. An exchange is a credit note plus a new invoice. A credit note against an earlier financial year’s bill is allowed. After 30 November of the following year (or the annual return’s date, if earlier, recorded per company and year; CGST s.34(2)), it is a financial credit note without GST, marked “GST can’t be reduced”: not in GSTR-1, and no reduction of output tax. It posts Dr Sales returns with the full refund, Cr Cash or the customer, and the stock comes back at the sale’s cost (ADR 0031 amendment of 22 Dec 2026, provisional). | The return limit per role holds; a full return nets the sale to zero; the credit note series is consecutive; tests on 30 November and 1 December of the following year, and with an earlier annual return date (the s.34(2) boundary) | S3 |
| **W1** Web counter: screen and button | /counter in the back office, online only (ADR 0035): a full-screen layout without the sidebar, a branch and counter picker when there is more than one, and “Back to back office” for users with other rights. The billing screen (scan or search, quantity, packs, discounts within limit, payment, receipt preview) is built as shared components in packages/ui. Its totals come from the server's preview (S1's builder, nothing saved); the TypeScript calculator moves to A4 (ADR 0035 §8). A “POS counter” button just before the notification bell (icon only on narrow screens) for users who may create sales at a branch; a user whose only right is billing lands on /counter after sign-in. One key map, shared with the Tauri app, that avoids browser-reserved keys (Ctrl+W, T and N, F5, F12). Each web counter is a registered counter with its own series per company and year, marked by `counters.kind`. | Tests for who sees the button and for 403 on /counter without the right; the preview's totals are the builder's; a keyboard- and scanner-only sale in the browser (NFR-8 checks); axe checks | S1 (moved ahead of S3 on 22 Dec 2026) |
| **W2a** Web counter: save and print | In two PRs (ADR 0035 §13). **W2a-1:** saving, numbering, posting, payments with the UPI QR, the 80 mm and 58 mm receipts, the session expiry and the server's refusals. **W2a-2:** the customer picker, the B2B rules, Rule 46(f) and the A4 and A5 copies. Rule 46(f)'s buyer details are typed on the bill and saved on the invoice only; the place of supply stays the shop's state, and delivery to another state is out of scope. A POST to a sales endpoint that saves the invoice and posts it through S3 (`postSale`) in one transaction, its number issued by the server with DocumentNumbering::issue() inside that transaction, by document type: a tax invoice and an invoice-cum-bill of supply from the invoice series, a bill of supply from its own; no device-issued numbers here. Payments as S3 stores them, split by mode. A UPI payment shows a QR filled with the amount, from the shop's UPI ID (a new setting), and the cashier confirms receipt with "Check the money has arrived in your UPI app. Never accept a screenshot." (no gateway yet, PAY-01 in Phase 3). The client-made invoice UUID is the idempotency key, so a double-click or a retry returns the first invoice. If the network fails, it refuses to save, keeps the cart on screen with a clear message in Hindi or English, and never prints an unsaved bill. If the session expires, the bill stays on screen and is still there once the cashier signs back in. A basic customer picker (by phone or GSTIN), because a B2B bill needs the buyer's GSTIN; full customer capture stays in A8. A B2B bill prints the buyer's name, address and GSTIN, and the place of supply with the state's name and code; a line without an HSN code is refused (at least 4 digits for an aggregate turnover up to ₹5 crore, 6 above), and a registered buyer's bill with taxable and exempt lines is refused ("For a GST-registered buyer, bill exempt items separately"); splitting it into a tax invoice and a bill of supply waits for a pilot that needs it (ADR 0035 §10). The save refuses on the server whatever the preview refuses: F9's refusal on screen is only a convenience. A bill to an unregistered buyer whose total including tax is ₹50,000 or more needs the buyer's name and address, the delivery address, and the state with its code (CGST Rule 46(f)); the save refuses without them. The rule's wording is on the taxable value; the total including tax is stricter, so it never misses (ADR 0035 §11, provisional). A bill of supply is numbered from its own series per counter; a tax invoice and an invoice-cum-bill of supply from the tax invoice series. The "Signatory name" setting prints under "Authorised signatory", and a saved B2B bill offers an A4 copy to sign. E-way bills are out of scope. Receipts at 80 mm and 58 mm (CSS @page size, the Rule 46 particulars, the thermal receipt’s layout) print through the browser and the Windows driver, and an A4 or A5 copy as a page the browser prints or saves as PDF, with no PDF library (ADR 0035 §12; S8 reprints the same pages). The UPI QR is drawn on the server as SVG with `bacon/bacon-qr-code`. The runbook covers Chrome’s --kiosk-printing for silent printing and the driver’s cash-drawer option. No QZ Tray or other print agent. | A retried save returns the same invoice and number; a failed save prints nothing and keeps the cart; numbers consecutive per web counter and per series; the session expiry test; every refusal of the preview refused by the save; the receipt and the A4 and A5 copies carry every Rule 46 particular; staging test steps in the PR | W1, S3, the three small PRs |
| **W2b** Web counter: returns | Returns and exchanges at `/counter` through S4: find the bill, choose what comes back, refund by mode, print the credit note. | A return posts its credit note; numbers consecutive in the credit note series; the role's return limit holds | W2a, S4 |
| **S5** Shifts | Open with cash, close with a count against expected totals by payment mode, manager approval, shift report. | Expected totals match the posted bills; the difference is recorded; nothing posted changes | S3 |
| **S6** Sync API: pull | `GET /api/v1/sync/pull` behind `device:sync`. It sends changed items, variants, packs, barcodes, price lists, tax rates and versions, units, customers, cashiers with PIN versions, and the settings map. Revocations come first. Keyset paging with an overlap window. | No row missed when timestamps tie or commits land out of order (tested); tenant isolation; archived rows sent as such; fixed query count per page | S1 |
| **S7** Sync API: push (two parts, ADR 0039) | `POST /api/v1/sync/push`: batches signed by the device key, with a per-device sequence. Each entry’s UUID is its idempotency key. Posts through S3 and S4 and creates customers through `PartyService`. PIN events are audited with the device as actor. A revoked device’s late batches go to a quarantine. A bill dated in a locked period is never refused: it posts on the first open day, reported late and flagged for review (S3’s rule). The Devices page shows the last sync and how many bills wait. Every push and pull answer carries `accepted_through`, where the server has all the device’s entries (ADR 0039 §11). S7a stores and numbers each bill on receipt and holds it as waiting to post; S7b posts through S3 and S4, including the bills that waited. | Exactly once under retries and replays; a forged or altered batch is refused; gaps are spotted; the quarantine accepts or rejects with an audit entry; a bill for a locked period posts on the first open day, flagged (tested) | S7a: S2, S6. S7b: S3, S4, S5 |
| **S8** Bills in the back office | Lists of invoices and credit notes, the bill view, and an A4 or A5 PDF reprint in one fixed, Rule 46-compliant format per paper size (template editing is Phase 3). A filter for bills flagged for review: reported late, or figures that differ. The A4 and A5 layouts are W2a's. | axe checks; fixed query counts; rights by branch | S3, S4 |
| **C0** Tauri spike | A throwaway Tauri 2 app on your low-end PC: the billing layout from `packages/ui` in WebView2, ESC/POS printing on 58 and 80 mm through the Windows spooler, scanner input, a SQLCipher database with FTS5 lookup timings, and a key in the TPM or the software keystore. | A written result; an ADR choosing Tauri or Electron (TDR-6); the lowest supported PC fixed; the exact crates and versions listed for your approval, including an offline QR generator for the UPI QR (ADR 0035 §12) | Hardware |
| **A1** Counter shell | `/counter`: Tauri 2, React, `packages/ui` tokens, Hindi and English, a signed updater. The Windows build runs only by hand or on a tag, to spare CI minutes. | The installer builds in CI and opens on the reference PC | C0, approval |
| **A2** Sign-up and sign-in | Device sign-up and approval, signed tokens, the lease, PIN sign-in online and offline under ADR 0023’s rules, wiping on revoke. | Each ADR 0023 offline rule tested, lockouts on the monotonic clock included | A1 |
| **A3** Local data | Encrypted SQLite, applying pulls, an FTS5 index of names, SKUs and barcodes, the settings map. Pulled rows are applied without enforcing parent-before-child order: a child can arrive a pull before its parent (ADR 0038 §7). | Lookup under 50 ms with 20,000 variants on the reference PC; the file is unreadable without the device key | A2, S6 |
| **A4** Billing screen | W1’s billing components from packages/ui, on the local database: scan or search, quantity, packs, discounts within limit, the TypeScript price and tax calculator, hold and recall, and the shared key map. | A keyboard- and scanner-only sale; fixture parity with the server; axe checks | A3, W1 |
| **A5** Pay, number and print | Split payments; bill, lines and outbox in one local transaction; the counter’s own invoice number; the ESC/POS receipt; A4 or A5 through the Windows print dialog; the cash drawer. | Save and print under 1 s on the reference PC; numbers consecutive across restarts | A4, S2 |
| **A6** Outbox and offline | A background push of signed batches, retries, the count of bills waiting, behaviour when the lease expires or the device is revoked. **Required:** whenever a push or pull answer’s `accepted_through` is below the last sequence number sent, the counter resends automatically from the next one (after a server restore, or entries lost on the way), and it keeps sent entries for at least 30 days (ADR 0039 §11). | The NFR-1 test passes, including killing the app mid-push and a power cut; after a server restore, the counter resends from `accepted_through` and every bill is posted once | A5, S7 |
| **A7** Returns at the counter | Find the original bill (local, or online for another counter’s), a partial return, refund by mode, an exchange, the printed credit note. | A credit note printed, synced once and posted; limits held offline | A6, S4 |
| **A8** Shifts, customers, credit | Shift open and close; capture a customer’s phone and name, or a GSTIN, at billing; credit sales within the limit (BIL-11, Should). | Shift totals match the server’s; personal data stays encrypted; credit limited by the last-synced balance less unsynced credit | A6, S5 |
| **A9** Release | Signed auto-updates, an install and recovery runbook, and the Phase 2 release test on the reference PC. | NFR-1, -2, -6 and -8 each with a written, dated result | All above |

## Decisions needed

Thirteen decisions, each with my recommendation, with your changes of 22 Dec 2026 applied. The first six are the ones you named, and the last two are yours. Each answer goes into the ADR of the PR that uses it; payment modes and printers are needed first (C0, S1).

| Decision | Recommendation | Why, and the alternative |
| --- | --- | --- |
| **Payment modes at launch** | Cash. UPI by a QR filled with the amount (upi://pay with pa, pn, am, cu=INR, and the bill number as tr), made from the shop’s UPI ID in settings, shown on screen and optionally on the receipt; the cashier confirms receipt, and the confirm dialog says “Never accept a screenshot as proof.” Card on the shop’s own terminal, recording only the mode and an optional reference. Credit for registered customers within their limit. Automatic confirmation waits for the payment provider (Phase 3). | The QR is made on the counter, so it works offline and needs no provider, and the customer can’t mistype the amount. Some UPI apps warn on or limit amount-filled payments to a personal UPI ID, so we test the main apps and advise a merchant UPI ID. The UPI ID is a new setting. Card data is never stored. The setting already lists these four modes; credit is off by default. |
| **Printers** | ESC/POS over USB through the Windows driver (raw printing): 80 mm first, then 58 mm, with the cash drawer opened by the printer. A4 and A5 through the normal Windows print dialog. Network printers later; no Bluetooth. Support the two or three models your shops actually use (for example a TVS RP-series and an Epson TM-T82X), confirmed in C0. | ESC/POS is the common language of Indian thermal printers. Testing named models gives a real supported list, not a promise. |
| **Offline limits** | The 7-day lease (ADR 0022) and 7-day offline PIN sign-in (ADR 0023) stay. The counter warns once bills have waited 1 hour and again at 24 hours, and stops new bills only when the lease runs out. Offline, credit is checked against the last-synced balance less unsynced credit. New customers may be added offline. Returns offline only for bills in this counter’s own database. | A shop keeps selling through a long outage, and the risks stay bounded: money owed and refunds are what can go wrong offline. |
| **Rounding** | Tax per line, half up to the paisa; the bill total rounded to the nearest rupee (the current default), with the difference posted to Round-off. Each business can choose 50 paise or none (the setting exists). | It is what customers expect at the counter, and Round-off already exists in the chart of accounts. |
| **GST invoice format at the counter** | The thermal receipt *is* the tax invoice, with the Rule 46 particulars: name, address and GSTIN; number and date; HSN per line, 4 or 6 digits by turnover; taxable value; rate and amount per tax; place of supply when it isn’t your state; the buyer’s GSTIN on B2B bills. A bill of supply for a composition company or an all-exempt bill; an invoice-cum-bill of supply for mixed bills. A4 or A5 on request. **Your CA checks the sample receipts from A5 before release.** | One legal document instead of a receipt plus an invoice. It covers the formats a retailer can need; whether any pilot is a composition dealer decides how much of the bill-of-supply path we test. |
| **How cashiers sign in** | A PIN on an enrolled, approved device, as built (ADR 0023): online at least once every 7 days. A discount or return beyond the cashier’s limit needs a manager’s PIN at the same counter, recorded on the bill. | It is already built and audited. A manager override at the counter matches how shops work. |
| **Lowest supported counter PC** | Windows 10 or 11, 64-bit, 4 GB RAM, a dual-core CPU, with an SSD recommended. Not Windows 7 or 8. | Tauri needs WebView2 and Electron no longer supports Windows 7 either, so this holds whichever C0 picks. Your low-end PC fixes the final figures. |
| **Returns policy** | Only against the original bill, within a number of days set per business (a new setting, default 30). Refund in cash or by the original mode. No store-credit wallet in Phase 2. | It keeps credit notes tied to a sale, as GST needs. Store credit is a loyalty feature (Phase 7). |
| **Cess** | Not in Phase 2, unless a pilot sells cess goods (tobacco, aerated drinks). | The tax masters don’t carry cess yet; adding it is a Phase 3 change if nobody needs it now. |
| **Updates and code signing** | Tauri’s signed updater, its key a GitHub secret, with update files served from the cPanel host as static files. Buy a Windows code-signing certificate before the pilot; testing doesn’t need one. | The updater is a plugin; what matters is an update URL that shops can reach (the repository is private, so not GitHub releases). Without a certificate, Windows SmartScreen warns on install. |
| **New packages** | Tauri 2 and SQLCipher are named in the architecture. C0 lists the rest with pinned versions for your approval: the SQLite binding, the Windows keystore binding and the updater plugin. A small ESC/POS encoder of our own instead of a printing library. | Each dependency on a shop PC is a risk; ESC/POS for receipts is a few hundred lines. |
| **Rule 46 consolidated invoice under ₹200** | Not in Phase 2: every counter bill is a full tax invoice. A possible Phase 3 setting: for an unregistered buyer who doesn’t ask for an invoice, bills under ₹200 are covered by one consolidated tax invoice at the end of each day (Rule 46 proviso). | It saves paper at busy counters, but changes numbering, the receipt and GSTR-1. Better done once the counter is stable. |
| **Pilot business** | Its AATO must be under ₹5 crore (the pilot runbook), because B2B e-invoices with an IRN arrive in Phase 5. For a business that e-invoicing applies to, the counter refuses a B2B bill with a clear message (ADR 0026’s check, from S1). | Above ₹5 crore, a B2B invoice without an IRN isn’t valid. B2C bills aren’t affected. |

## What you provide or test

The hardware is needed before C0, a practising CA’s confirmation of the provisional answers before any real shop bills, and the rest by the PR named.

**Hardware (before C0)**

- [ ] The lowest Windows PC you will support: Windows 10 or 11, 4 GB RAM. Ideally a second one with a TPM 2.0, to try both key stores.
- [ ] An 80 mm USB ESC/POS thermal printer, and a 58 mm one if you will sell into 58 mm shops. A cash drawer if you have one.
- [ ] A USB barcode scanner in keyboard (HID) mode that sends Enter after each code, and a few printed labels: EAN-13, UPC-A, and the bag barcode from the QA data.

**Answers and reviews**

- [x] Your provisional answers to the CA questions (22 Dec 2026): the cost of sales, stock valuation, books per GSTIN, the apparel band, retention, the late credit note, and the sample receipts' questions 3 to 7.
- [ ] A practising CA confirms those answers before any real shop bills, and answers the sample receipts' questions 1 and 2 (the particulars, and the choice of document); then a check of sample receipts from A5 before release.
- [ ] The decisions above, payment modes and printers first.
- [ ] Approval of the crate list C0 produces.
- [ ] A native speaker’s review of the counter’s Hindi before the release test.

**Accounts and secrets (before A1 and A9)**

- [ ] Tauri’s updater signing key, added as a GitHub secret. I give you the command; it is never pasted in chat.
- [ ] A Windows code-signing certificate, before the pilot only.

**Tests you run yourself**

- [ ] S0: one run of the Rollback workflow on staging.
- [ ] Staging steps in each server PR, with QA data as now. For W1, W2a and W2b: a keyboard- and scanner-only sale in Chrome on staging, and receipts printed on your 80 mm and 58 mm printers through the Windows driver.
- [ ] On the reference PC, per app PR: timing lookups (A3) and save-and-print (A5), the offline test (A6) and a keyboard- and scanner-only sale (A4).
- [ ] A9: the release test, NFR-1, -2, -6 and -8, signed off with dates.

## Risks and architecture changes

Nothing in this plan changes `docs/architecture.md`. Four points need new ADRs, one amends ADR 0031, and two constraints outside Phase 2 need a decision soon:

- **Counter-issued numbers (S2).** §8 already gives each counter its own series. But the standing rule “issue numbers only through `DocumentNumbering::issue()`, inside the saving transaction” can’t hold offline. The ADR keeps `issue()` for server documents and web counters, and adds `record()` for device counters, with the same Rule 46 checks in the database.
- **The counter’s figures are the legal document.** §8 makes the counter’s database the record for its bills, so the server posts the printed figures. If its own calculation differs, it flags the bill for review rather than refusing it; shared fixtures make that rare.
- **The web counter (ADR 0035, in S0).** An online-only counter at `/counter` in the back office. It isn’t offline-capable, so it doesn’t count toward NFR-1; the Tauri app stays the offline counter. Its billing screen lives in `packages/ui` and A4 reuses it. The server issues its numbers through `issue()`, a client-made invoice UUID makes a retry return the first invoice, and no bill prints unless it is saved. Receipts print through the browser and the Windows driver, with no print agent.
- **Cost of sales and late bills (ADR 0031 amendment, in S0).** Purchases debit Stock, and each sale moves its cost from Stock to Cost of goods sold at weighted average, as the stock ledger already enforces. A counter bill dated in a locked period is never refused or held: it posts on the first open day, reported late, and is flagged for review.
- **Tauri or Electron, and Windows 10 at least.** This follows C0 (TDR-6, §15).
- **Real bills need the production host.** ADR 0001 allows only test data on this US host. Phase 2 can finish “in test”, but the Phase 3 pilot (a real retailer for a month) can’t start until the Indian region and production PostgreSQL are chosen. That decision should come during Phase 2, not after it.
- **Pilot criteria.** The pilot business’s AATO must be under ₹5 crore, because B2B e-invoices with an IRN arrive in Phase 5. The criteria are written down in `docs/runbooks/pilot.md` (in S0).

| Risk | Impact | Mitigation |
| --- | --- | --- |
| WebView2 rendering or printing differs on low-end PCs | Defects at the counter | C0 on your PC first; Electron is the fallback (TDR-6) |
| A sync cursor misses rows when commits land out of order (PostgreSQL 10 keeps no commit timestamps) | A counter sells at an old price | Pull with an overlap window and apply idempotently; S6 tests ties and late commits |
| A counter PC dies before its bills sync | Lost bills and a gap in the series (Rule 46) | Push every few seconds when online; the gap report names the counter; a recovery runbook in A9; the warning after 1 hour unsynced |
| The counter’s clock is wrong | Wrong invoice date or financial year | Compare with server time at each token refresh, and refuse to bill when it is more than 5 minutes off while online; offline, the monotonic clock since the last sync |
| Tax or price calculation differs between counter and server | Posted figures disagree with the printed bill | The same fixtures for both calculators; the server posts the printed figures and flags differences |
| The CA corrects a provisional answer | Built work changes before the pilot | Each answer is recorded in its ADR as provisional; a correction is its own amendment and PR, and no real shop bills until a practising CA confirms |
| CI minutes (a Windows runner costs about 1.7× a Linux one: $0.010 against $0.006 a minute) | We hit the monthly limit | Build the counter only by hand or on a tag; Rust and front-end checks on Linux |
| Lookup or save too slow with SQLCipher on old disks | NFR-2 missed | Measured in C0 and A3; FTS5 index and prepared statements; SSD recommended |
| No TPM on many shop PCs | Keys only in software | Shown on the Devices page (ADR 0023); an Admin may refuse to approve a software-only PC |
| Scanners differ (suffix, keyboard layout, speed) | Missed or mangled scans | Test your scanner in C0; the suffix and a scan-speed threshold become counter settings |
| The web counter loses its network during a save | An unsaved bill printed, or a bill saved twice | It refuses to save, keeps the cart and prints nothing; the client’s invoice UUID makes a retry return the first invoice (W2a tests both) |
| Browser receipts differ by printer driver | Cut-off text or wrong margins, mostly on 58 mm | Fixed @page sizes tested on your printers; Chrome’s --kiosk-printing and the driver’s drawer option in the runbook |
