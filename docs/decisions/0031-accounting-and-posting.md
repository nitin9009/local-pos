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
- **Stock** is Tally's way: purchases are an expense, and closing stock comes from the stock ledger. Posting a cost on each sale fails when an offline counter sells goods whose purchase isn't entered yet. How it is valued is for PR-14's ADR. *Nitin is confirming with his CA.*

### 6. Offline bills (Phase 2)

- A counter sends the bill with its own ID, number and payments. The server chooses the accounts, one transaction a bill.
- The printed bill stands: it is posted as issued, and a difference in price or tax is flagged for review.
- **A bill for a locked day is held,** with the reason, and the owner and Accountants are told. They unlock the books, or post it on the first open day: `document_date` stays the bill's, `posting_date` is that day, and `reported_late` is set.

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
- **Waiting on Nitin's CA:** books per GSTIN, and purchases as an expense.
- **Revisit** the lock when GST filing is built (suggest one), and the combined-PAN report in Phase 7.
