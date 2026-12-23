# 0031. Accounts, financial years and the Posting Service

- Status: Accepted
- Date: 2026-12-11
- Deciders: Nitin (product owner)
- Relates to: architecture.md §4 (posting), §7 (data model, financial-year locking), ACC features; ADRs 0005 (milestone 1), 0014 (tenant tables, `books_begin_on`), 0015 (audit log), 0018 (permissions), 0021 (guards), 0024 (support access), 0025 (document numbers), 0026 (tax), 0029 (parties)

## Context

Every sale, purchase and payment must reach the books the same way, in double entry, and never change afterwards. PR-13 builds the books in three steps:

| PR | What |
| --- | --- |
| 13a | Chart of accounts, GST accounts, financial years, locking |
| 13b | Vouchers, the Posting Service and the database's checks; opening balances, journals, reversals |
| 13c | Account and party ledgers, a trial balance check, no anonymising a party with a balance |

Nitin approved the plan on 11 Dec 2026, and answered its six questions (below). The stock ledger is PR-14. Payment vouchers, bill-by-bill matching and the financial statements are Phase 4.

Two gaps turned up, both closed in 13a: nothing created financial years, and `companies`, `branches` and `financial_years` could be deleted.

## Decision

### 1. One set of books per company

A company is a GSTIN. Its accounts, years, lock and (13b) voucher numbers are its own, so GST accounts never mix and an Accountant can be given one company. A business with two GSTINs on one PAN gets a combined report in Phase 7. *Nitin is confirming with his CA.*

### 2. Chart of accounts (13a)

| Table | Holds |
| --- | --- |
| `account_groups` | Company, parent group, `nature` (asset, liability, income, expense), name, `system_key` for a built-in one, `archived_at` |
| `accounts` | Company, group, name, `system_key` for a built-in one, `archived_at` |

- **Groups are Tally's 28,** by the names accountants and the Tally export use. Each is shown with plain words ("Sundry Debtors: customers who owe you") and maps to a heading in the financial statements (Schedule III, and ICAI's format for non-companies) for Phase 4. `ChartOfAccounts` holds them.
- **The business adds its own groups and accounts** under them. A group takes its parent's nature; an account moves only within its nature. An expense never becomes an asset.
- **Built-in groups never change.** Accounts the application posts to (`ChartOfAccounts::REQUIRED`) can be renamed, not moved or archived. The other starting accounts (rent, salaries, …) are the business's.
- **Documents find an account by `system_key`,** never by name. A key is never renamed or removed.
- **The database enforces** that a group's parent has its company and nature and that an account's group is in its company (composite foreign keys), one built-in account per key, and one name in use per company.
- **Installed by** `CompanyService::create` for a new company, and `permissions:sync` on every deploy for the rest. `ChartInstaller` adds only what is missing, and one audit entry (`chart.installed`) lists it.
- **Nothing is deleted:** archived and restored, audited.

**GST accounts**, one per tax. The rate, the supply type and whether the buyer is registered are on each voucher line (13b), so returns split by rate without an account for each.

| Account | Purpose |
| --- | --- |
| Output CGST, SGST, IGST | Tax on sales |
| Input CGST, SGST, IGST | Credit on purchases |
| RCM payable, one per tax | Reverse charge owed, paid in cash |
| RCM credit not yet claimable, one per tax | Moves to Input once that tax is paid |
| GST electronic cash ledger | Money deposited on the portal |

A company in a union territory that levies it sees UTGST for SGST. There is no cess account: compensation cess ended on 1 February 2026.

**Parties are a sub-ledger.** One Customers account under Sundry Debtors and one Suppliers account under Sundry Creditors; each voucher line on them names the party. Nothing else goes under those two groups. A party that both buys and sells gets one statement, with the net. Names stay in `parties`, so anonymising works. The Tally export makes one ledger per party.

### 3. Financial years and locking (13a)

- **A year** is 1 April to 31 March (ADR 0014). The books begin on `books_begin_on` of the first; the setup wizard asks for the day, and it can change until the first posting (13b). Existing companies began on 1 April 2026.
- **Years open by themselves:** `financial-years:open` runs at 00:05 India time. The next one can be opened early. `financial_years.locked_at` marks a year closed because the books now begin after it.
- **The lock is a day, not a year:** `companies.books_locked_through`. Nothing may be posted on or before it, so a month can be closed once its GST return is filed. It only moves forward; going back is unlocking.
- **Only Admins lock or unlock.** `financial_years.lock` is listed in `permissions.admin_only`: it can't be given to another role, and a role that somehow stores it still can't use it.
- **Unlocking needs a reason,** which is audited, and the owner gets a notice. Suggesting a lock when a return is filed comes later.
- **No year-end entries.** Balances carry forward, and past profit is worked out from the ledger, as in Tally.

### 4. Vouchers and the Posting Service (13b)

Everything is posted by one service, in one transaction with its document. A voucher has a company, a number from `DocumentNumbering` (per company and year), a kind, the document it came from, two dates, and lines. Amounts are `bigint` paise.

**Two dates.** `document_date` is the bill's, and decides its GST period and tax rates. `posting_date` is when it entered the books, and is what the lock and the ledgers go by. They differ only for a bill that arrived after its month was locked; `reported_late` marks it.

**Lines** hold the account, the party, debit or credit, and for GST: the rate, the supply type (taxable, exempt, nil-rated, non-GST) and B2B or B2C. GSTR-1 and GSTR-3B are built from lines alone.

**What the database refuses:**

1. **An unbalanced voucher.** A deferred constraint trigger checks at commit. The service also runs it early, with the tenant set, since row-level security could hide the lines at commit; a check that sees no lines fails.
2. **Adding to it later.** The voucher stores its line count and total.
3. **Changing it.** The runtime user can only SELECT and INSERT, and a trigger refuses the rest. A voucher is reversed, once at most.
4. **The wrong account.** A line's account is its voucher's company's. Customer and supplier lines name a party; other lines don't.
5. **A closed date.** Posting takes `FOR SHARE` on the company's row, so the books can't be locked halfway through.

**No double posting.** A posting's key is its company, document type, document ID, and post or reverse. The same content again returns the voucher that exists; different content is refused and flagged.

**Indexes:** `(tenant_id, company_id, party_id, voucher_date, id)` on lines for party statements, with the query count tested.

**Support never posts,** whatever write access the business approves: `accounts.*`, `vouchers.*` and `financial_years.*` may never be in `support.write_permissions`, and boot refuses it.

### 5. Posting rules

One pure rule per document turns it into lines. PR-13 builds opening balances, journals and reversals; the rest come with their documents.

| Document | Debit | Credit | Built |
| --- | --- | --- | --- |
| Opening balance | As typed; a difference to "Difference in opening balances" | | 13b |
| Journal | As typed | | 13b |
| Reversal | What was credited | What was debited | 13b |
| Sale | Cash, UPI or cards awaiting settlement, or the customer | Sales, Output GST | Phase 2 |
| Sales return | Sales returns, Output GST | Cash or the customer | Phase 2 |
| Purchase | Purchases, Input GST | The supplier | Phase 3 |
| Purchase return | The supplier | Purchase returns, Input GST | Phase 3 |
| Reverse charge, as well | RCM credit not yet claimable | RCM payable | Phase 3 |
| RCM tax paid | RCM payable | GST electronic cash ledger | Phase 4 |
| RCM credit claimed | Input GST | RCM credit not yet claimable | Phase 4 |
| A customer pays | Cash or bank | The customer | Phase 4 |
| A supplier is paid | The supplier | Cash or bank | Phase 4 |

- **Rounding** goes to Round-off.
- **Stock** is Tally's way: purchases are an expense, and closing stock comes from the stock ledger. Posting a cost on each sale fails when an offline counter sells goods whose purchase isn't entered yet. How it is valued is for PR-14's ADR. *Nitin is confirming with his CA.* *Superseded on 22 Dec 2026: purchases debit Stock, and each sale moves its cost to Cost of goods sold (amendment below).*

### 6. Offline bills (Phase 2)

- A counter sends the bill with its own ID, number and payments. The server chooses the accounts, one transaction a bill.
- The printed bill stands: it is posted as issued, and a difference in price or tax is flagged for review.
- **A bill for a locked day is held,** with the reason, and the owner and Accountants are told. They unlock the books, or post it on the first open day: `document_date` stays the bill's, `posting_date` is that day, and `reported_late` is set. *Changed on 22 Dec 2026: such a bill is never held or refused (amendment below).*

### 7. Rights

| Permission | Who has it | What it allows, at the company |
| --- | --- | --- |
| `accounts.view` | Accountant | See the accounts and years |
| `accounts.manage` | Accountant | Add, rename, move, archive and restore accounts and groups |
| `financial_years.manage` | Admin | Open the next year; change the day the books begin |
| `financial_years.lock` | **Admin only, never given** | Lock and unlock the books |
| `vouchers.post`, `vouchers.reverse` | Accountant | From 13b |

## Consequences

- **Easier.** Every later document needs only its rule. Reports read one ledger.
- **Harder.** A mistake in the books is fixed by reversing it, never by editing.
- **Out of scope:** TDS and TCS, cost centres, budgets and multiple currencies.
- **Waiting on Nitin's CA:** books per GSTIN, and purchases as an expense. *Updated on 22 Dec 2026 (amendment below).*
- **Revisit** the lock when GST filing is built (suggest one), and the combined-PAN report in Phase 7.

## Amendment (2026-12-18): what 13b built

As decided above, with these details and one addition. Nothing here changes a decision; the addition (the lock in the database too) only refuses more.

**Tables.** `vouchers` and `voucher_lines`, tenant tables with row-level security, never deleted (`TableGuards::NEVER_DELETE`). The runtime user has SELECT and INSERT only.

**The database refuses**, beyond §4's list:

- **A closed day.** A `BEFORE INSERT` trigger (`vouchers_open_period`) checks that the posting date falls in the voucher's year, is on or after the day the books begin, is after `books_locked_through`, and that the year isn't closed. This is the addition: the lock holds even if a later code path forgets the service.
- **Dates that disagree.** `posting_date >= document_date`, and `reported_late` is true exactly when they differ.
- **A second reversal, or reversing a reversal.** A unique index on `reverses_voucher_id`, the idempotency key itself (a reversal's key is its original's document with the action `reverse`), and the period trigger.
- **Lines out of step with their voucher.** A line carries its voucher's posting date, through a composite foreign key, so ledgers read lines alone.
- **A party on the wrong line.** The trigger (`voucher_lines_party`) checks that a party is named exactly on the customers and suppliers accounts. Whether the party is a customer or a supplier is checked by the service only: a party's flags may change later, and the lines must stay valid.

The balance trigger is one function on both tables, `DEFERRABLE INITIALLY DEFERRED`, with invoker's rights: with no tenant set it sees no rows and refuses (tested). The service runs it early with `SET CONSTRAINTS … IMMEDIATE`, then back to `DEFERRED`. Every new trigger is in `PrivilegeGuard::TRIGGERS`.

**Numbers.** `DocumentNumbering::issueForCompany()`: one series per company, kind and financial year of the posting date, `JV/26-27/00001` (journal), `OB/…` (opening balances), `RV/…` (reversal), 14 characters. The document-number type checks now allow these three types.

**Lines** also hold the place of supply (two-digit state code), which GSTR-1 needs to split inter-state from intra-state. Journals leave the GST fields empty; the billing PRs fill them.

**Index.** The party index is `(tenant_id, company_id, party_id, posting_date, id)`, partial on `party_id IS NOT NULL`. It uses `posting_date`, not `voucher_date`, because ledgers go by the day a voucher entered the books. `App\Accounting\Ledgers` reads a party's or an account's lines a page at a time (keyset), in two queries, with the count tested (three from 13c, which loads each line's party or account too). The ledger pages (13c) use it.

**The service.**

- **Support.** It refuses any request in support mode, whoever it names. Even if the Gate allowed it, it would still refuse (tested with an elevation that lists `vouchers.post`).
- **Locks.** It takes `FOR SHARE` on the company row (against locking) and on the accounts it posts to (against archiving).
- **A repost with different content** is refused with `PostingConflict`, logged without party data, and audited as `voucher.repost_refused`.
- **Audit.** `voucher.posted` and `voucher.reversed` record the lines by account and party ID, never a party's name.

**A locked day.** A journal or a reversal can ask for the first open day: `document_date` stays as typed, `posting_date` is the day after the lock, and `reported_late` is set. Otherwise it is refused, with a reason. Opening balances are always dated the day the books begin.

**Opening balances** are for assets and liabilities only. Customers and suppliers are entered line by line, with the party. Whatever doesn't balance goes to `opening_difference`, and that account can't be typed into.

**Changes to 13a:**

- The day the books begin can't change once anything is posted.
- An account with a non-zero balance can't be archived.

**Pages:** Accounts → Vouchers (the list, keyset-paged), a voucher (its two dates, its lines, the reversal form), New journal and Opening balances.

- The form's entry ID is made by the server for each visit, so sending a form twice posts it once.
- A party is found by a partial reload (`partyLookup`, name, phone or GSTIN). Only its ID, name and GSTIN are sent.

## Amendment (2026-12-18): after testing 13b on staging

- **No opening balance on Stock.** Opening stock is entered item by item with the stock ledger (PR-14), which posts its value. Taking it here too would let the two disagree. The opening balances form leaves Stock-in-hand out, and the service refuses it.
- **A reversal belongs in the original's period,** for GST too. Its date defaults to the day the original was posted. When that day is locked, "post on the first open day" is ticked and the lock is named on the page. The reversal then keeps that date as its `document_date`, enters the books on the first open day as its `posting_date`, and is `reported_late`, as a late bill is (§6). *Changed on 18 Dec 2026 after review: the first version moved the date itself to the first open day.*
- **Account names in the reader's language.** Built-in accounts and groups are shown under the same translated name everywhere: the chart of accounts, vouchers, forms and (13c) ledgers. The name comes from `Account::shownName()` and `AccountGroup::shownName()` until the business renames it.
- **The unlock notice** carries the reason, with the days locked up to before and after.

## Amendment (2026-12-18): what 13c built

**Ledgers.** Accounts → Chart of accounts links each account to its ledger, and a customer's or supplier's page links to the party's ledger in a company (with the company picker when there are several). Voucher lines link to both.

- **By posting date.** Lines are listed and totalled by `posting_date`, the day they entered the books. A line reported late shows its `document_date` beside it.
- **The days.** The page shows the financial year so far unless other days are chosen. An end date before the start date is refused by its field.
- **Opening balance.** This is everything before the first day. Income and expense accounts start each financial year at nil, so their opening balance counts only from the start of the year the first day falls in. Opening balances posted on the day the books begin are lines of that day. They are not folded into the opening balance, so they show with their voucher.
- **Running balance.** Shown as debits less credits, with Dr or Cr. There are a hundred lines a page (keyset on posting date and ID). A later page starts from the balance brought forward.
- **Totals.** The totals and the closing balance are for all the days chosen, not just the page.
- **Particulars.** Each line shows the voucher's lines on the other side: by party where they name one, otherwise by account. "Several accounts" is shown when there is more than one.
- **Queries.** A page is a constant number of queries, whatever its length. One aggregate (with `FILTER`) gives the opening balance, the totals and the balance brought forward. Three reads give the lines with their vouchers and parties or accounts, and three more give the other side.

**Trial balance.** Accounts → Trial balance shows every account's balance in a company as on a day, by posting date. Accounts are grouped as in the chart, and a group's balance includes the groups inside it.

- **Profit and loss.** Balance-sheet accounts count everything up to the day. Income and expense accounts count only the financial year the day falls in. What they made in earlier years is one row, "profit and loss from earlier years", until closing entries carry it to capital (a later PR).
- **The check.** The page says whether the debits equal the credits. `books:check` checks every company of every business at 02:45 IST. A difference is logged by business and company ID only, with the amount, and the command fails.
- **Speed.** It is three queries: one grouped aggregate over the company's lines up to the day, then the accounts and groups. At the volumes of a shop this is fast. Running totals per account and day can replace the aggregate later without changing the page.

**Anonymising a party** is refused while it has a balance in any company (ADR 0029 §5). `PartyBalances` answers from `voucher_lines`, per company. The Posting Service now reads the parties it posts to `FOR SHARE`, as it does accounts. A posting and an anonymisation therefore can't pass each other: the second to arrive waits, then sees the lines or the archived party.

**Rights.** All three pages need `accounts.view` at the company. The party ledger lists only the companies where the user holds it. Support can see them, as with every `.view`. There is no export or download yet; when one comes, it is its own permission.

## Amendment (2026-12-18): after testing 13c on staging

- **`books:check` counts what it checks.** On the host it printed "Checked 0 company trial balance(s)" although a business had a company with vouchers. It did run each business inside `TenantContext::run`, but its counts were passed by reference through an arrow function, which captures by value, so every count and every problem was lost. Now:
  - the counts come back from the closures as values;
  - before reading, the command checks that `app.tenant_id` on the session is the business's own, and logs CRITICAL and fails if not;
  - `ArrowFunctionReferencesTest` names any file that passes a reference through an arrow function.
- **What it can't know.** Nothing outside row-level security says whether a business has a company: the tenant table has none, and reading past the policy is not allowed. So "no company checked although one exists" is caught by the session check above, per business, rather than by a count.
- **The other scheduled commands** (`financial-years:open`, `permissions:sync`, `notices:prune`, `support:expire`, `audit:verify`) each run every business inside `TenantContext::run` and return their counts. `devices:prune` and `db:privileges:check` read platform tables only.
- **Narrow screens.** In a ledger, Date, Debit, Credit and Balance always show:
  - the voucher is its own column from 1280px, and under the date below that;
  - the particulars are their own column from 640px, and under the date below that;
  - the party or account column shows from 1280px, and is in the particulars cell below that;
  - the opening, brought-forward and closing rows have the same cells as a line.

## Amendment (2026-12-22): the cost of sales, and late counter bills

Nitin approved the Phase 2 plan on 22 Dec 2026 with two changes to this record. §5's "Stock" bullet no longer described what is built: since ADR 0032 the database makes every voucher's stock moves worth what it moves the Stock account by, and write-offs post their cost. "Purchases are an expense" would contradict both.

### Stock and the cost of sales (replaces §5's "Stock" bullet)

- **A purchase of stocked goods debits Stock,** with its moves in, not Purchases. A bill for services or anything not stocked goes to its expense account. The `purchases` account stays, because a key is never removed; Phase 3 decides what posts to it.
- **A sale moves its cost from Stock to Cost of goods sold,** in the sale's own voucher. The cost comes from the outward method, weighted average by default (ADR 0032). Cost of goods sold is a new built-in account under Direct Expenses, added by S3.
- **A sales return brings the stock back at the sale's own cost:** Dr Stock, Cr Cost of goods sold.
- **The posting rules become:**

  | Document | Debit | Credit | When |
  | --- | --- | --- | --- |
  | Sale | Cash, UPI or cards awaiting settlement, or the customer; Cost of goods sold | Sales, Output GST; Stock | Phase 2 (S3) |
  | Sales return | Sales returns, Output GST; Stock | Cash or the customer; Cost of goods sold | Phase 2 (S4) |
  | Purchase | Stock (stocked goods) or the expense, Input GST | The supplier | Phase 3 |
  | Purchase return | The supplier | Stock, Input GST | Phase 3 |

- **The worry in §5 is answered by ADR 0032.** An offline counter may sell goods whose purchase isn't entered yet. Stock may go below zero, and the cost is the average on the posting date, or else the saved cost. If there is neither, the sale is still never refused; S3's ADR settles how its cost is found.
- **Nitin's CA is asked:** "Purchases are debited to Stock and each sale moves its cost from Stock to Cost of goods sold, valued at weighted average. Is that acceptable?" The answer is needed before S3.

### Books per GSTIN (§1): the legal basis

Each registration is a distinct person under CGST s.25(4), and s.35(1) requires accounts and records at each place of business named in the registration. One set of books per company (GSTIN) follows from both. It stays on the CA's list as a confirmation.

### Late counter bills (replaces §6's third bullet)

- **A counter bill dated in a locked period is never refused or held.** It posts on the first open day, as a reversal does (amendment of 18 Dec 2026):
  - `document_date` stays the bill's;
  - `posting_date` is the day after the lock;
  - `reported_late` is set, and the bill is flagged for review;
  - the owner and Accountants get a notice.
- **The lock still holds:** nothing enters the books on or before `books_locked_through`, and `vouchers_open_period` is unchanged.
- **This applies to device counters (S7) and the web counter (ADR 0035).** S3 and S7 test it.
- **Why.** The bill is already printed and handed over, and it is a tax invoice. Refusing it at sync would leave a printed bill outside the books. Holding it would leave the ledger wrong until someone acted. `document_date` still decides its GST period, and the flag lists it for the Accountant to report.

### Consequences

- **Waiting on Nitin's CA, before S3:**
  - books per GSTIN (a confirmation);
  - stock and the cost of sales (the question above);
  - the valuation method (ADR 0032).
- **S3 adds** the Cost of goods sold account, the sale's cost lines and stock moves, and the late-bill rule with its tests.

## Amendment (2026-12-22): the CA questions' provisional answers

Nitin answered the CA questions on 22 Dec 2026. The answers are **provisional, pending CA confirmation before any real shop bills**: they are his, not yet signed by a practising CA. S3 goes ahead on them; a practising CA signs them off before the first real sale, and a correction then is its own amendment.

### Books per GSTIN (§1): confirmed

- Each company (GSTIN) keeps its own accounts, financial years, lock and voucher numbers.
- **The per-PAN combined report (Phase 7) eliminates stock transfers between the PAN's GSTINs.** A transfer between two GSTINs is a supply (CGST Schedule I) and sits in both sets of books; adding them up without removing it would count the same stock and turnover twice.

### Stock and the cost of sales: confirmed

- The amendment above stands: purchases of stocked goods debit Stock, and each sale moves its cost from Stock to Cost of goods sold. S3 builds it.
- **Backlog (#121):** a year-end write-down of stock to net realisable value (AS 2), posted through Stock written off as a stock adjustment (ADR 0032), never a journal.

### Retention

- **The books and the audit log are kept for at least 8 financial years.** Neither is ever deleted today, so nothing changes now.
- **A customer's details printed on a bill stay with the bill,** for as long as the bill is kept.
- **Contact details kept only for lookup or marketing** are erased 3 years after the customer's last purchase, or when they withdraw consent. The DPDP Act's erasure duties apply from 13 May 2027; this is built in Phase 3 or 4 (#122), through `PartyService` (ADR 0029).
- **Processing logs are kept for at least 1 year.**

### Credit notes after the s.34(2) cutoff (S4)

- **Allowed, as a financial credit note without GST.** It is not reported in GSTR-1 and doesn't reduce output tax.
- **Posting:** Dr Sales returns with the full refund, Cr Cash or the customer. The stock comes back at the sale's own cost: Dr Stock, Cr Cost of goods sold.
- This replaces the Phase 2 plan's "its tax part is refused" for S4.

### Consequences

- The CA no longer gates S3; the first real shop bill still waits for a practising CA's signature on these answers.
- Phase 7's combined report has a stated rule. #121 and #122 are in the backlog.

## Amendment (2026-12-23): the annual return's date (S4, ADR 0041)

- **Each financial year records the day its annual return was filed** (`financial_years.annual_return_filed_on`, empty until then). It decides how long credit notes against that year's bills reduce GST: up to 30 November after the year, or that day, if earlier (CGST s.34(2), `App\Sales\CreditNoteCutoff`).
- **Change it only through `FinancialYears::recordAnnualReturn()`**, with `financial_years.manage` at the company, on the Financial years page. Only a year that has ended takes a date, on a day after the year ends and no later than today. Clearing it is allowed. Each change is audited as `books.annual_return_recorded`, with the old and new dates.
- **Recording the date changes no posted voucher.** It applies to credit notes saved afterwards.
- **A new built-in account,** Exchange adjustments (`exchange_clearing`, under Current Liabilities), carries an exchange's settled part from its credit note to its new bill (ADR 0041 §9). Journals can't touch it, and `books:check` reports any exchange it doesn't net to nil for.
- **A new voucher kind,** `sale_return`, numbered with its credit note's own number. Like a sale, it is never reversed.
