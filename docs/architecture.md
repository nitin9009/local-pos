# Retail POS Architecture & Features

Nov 20, 2026

&#91;embedded content: Overview · how a sale moves from the counter to the books and outputs, in 9 numbered steps\]

A sale is scanned, paid and printed at the counter, saved to its local database, synced to the cloud, posted to the accounts, stock and GST ledgers in one transaction, and then sent on to the GSP, WhatsApp, the owner's PWA, the back office and the accountant. Section 4 walks through every step.

**See it animated:** [Retail POS Live Flow](https://claude.ai/artifact/YYtXzDfH3g5EsHaLMycjE5) follows bills through these steps in two views: an Overview of the nine main steps, and a Detailed view of all sixteen with the technology and failure handling for each. It has an offline switch and marks every third-party service.

## 1. Purpose, scope and evidence policy

This document defines the technical architecture of a retail point-of-sale and accounting product for Indian retailers, delivered as a cloud service with an offline-capable counter application, plus an optional Distributor Management System (DMS) module that synchronises with distributors' Tally installations. It is intended for the engineering build and for technical due diligence.

**In scope:** counter billing, inventory, purchasing, double-entry accounting, GST compliance, external integrations, security, infrastructure and the DMS–Tally connector. **Out of scope:** pricing, go-to-market and visual design.

**Evidence policy**

- Every statement about a law, regulation, product or technology cites a source as \[R#\]; all sources are listed in section 16 and were checked on 20 November 2026.
- Statements labelled **Decision** are design choices made by this document. Each one states its reason and, where relevant, the evidence it rests on.
- Numeric targets in section 5 are acceptance criteria to be proven by testing. They are not measured results.
- Anything that still needs validation is listed in section 15 and is not presented as fact.

**Terminology:** *Must* means mandatory for release; *Should* means expected unless a reason is recorded.

## 2. Architecture at a glance

The platform is a modular Laravel application on PostgreSQL in the cloud, an offline-first desktop counter that bills from its own local database, a mobile Progressive Web App (PWA) in the initial phase, and a Windows connector for the DMS. Section 6 records the reason for each choice.

| Component | Technology | Responsibility |
| --- | --- | --- |
| Application server | Laravel 13 (PHP 8.3 or later) served by Laravel Octane with FrankenPHP | Business logic, posting, REST API for counters and mobile, back-office pages |
| Primary database | PostgreSQL | Books of account, inventory, tenant isolation |
| Cache and queues | Redis with Laravel Horizon | Caching; background jobs for GST, WhatsApp and reports |
| Back office | Inertia.js with React and TypeScript | Web interface rendered through Laravel routes and controllers |
| Counter application | Tauri 2 with React, SQLite (FTS5 search, SQLCipher encryption) | Offline billing, receipt printing, scanners and scales |
| Mobile application (initial phase) | Progressive Web App built from the same React and TypeScript code; a native app is deferred (TDR-12) | Owner dashboard and mobile billing, installed from the browser |
| DMS connector | Go, running as a Windows service | Two-way sync between a distributor's TallyPrime and the cloud |
| External services | GST Suvidha Provider (GSP), payment gateway, WhatsApp Cloud API, SMS gateway (all third-party; see section 11) | E-invoice and e-way bill, payment confirmation, customer messaging |

&#91;embedded content: system architecture · 3 apps, cloud API, 3 external services\]

Counters write bills locally and sync through the API. The Posting Service writes the accounting and stock ledgers in one database transaction; calls to the GSP, payment gateway and WhatsApp run as queued jobs so that a slow external service never blocks billing.

Laravel 13 was released on 17 March 2026, requires PHP 8.3 or later, and receives security fixes until 17 March 2028 \[[R1](https://laravel.com/docs/13.x/releases.md)\].

## 3. Features

The product covers 79 features across 12 modules, from counter billing to statutory GST compliance. Priority and release phase are **Decisions** of this document: *Must* features ship in the phase shown, *Should* features follow when the phase allows, *Could* features are scheduled on demand. Phase numbers refer to the delivery plan in section 14.

| ID | Module | Feature | What it does | Priority | Phase |
| --- | --- | --- | --- | --- | --- |
| BIL-01 | Billing | Barcode and name search | Add items by scanning or typing part of the name; instant lookup from the local database | Must | 2 |
| BIL-02 | Billing | Keyboard-first operation | Function-key shortcuts for new bill, hold, recall, payment and print; mouse optional | Must | 2 |
| BIL-03 | Billing | Hold and recall bills | Park a bill while serving another customer, then resume it | Must | 2 |
| BIL-04 | Billing | Pricing and discounts | MRP, tax-inclusive or tax-exclusive prices, line and bill discounts, round-off | Must | 2 |
| BIL-05 | Billing | Split payments | One bill paid by any mix of cash, UPI, card and customer credit | Must | 2 |
| BIL-06 | Billing | Returns and exchanges | Return or exchange against the original bill; issues a credit note | Must | 2 |
| BIL-07 | Billing | Receipt and invoice printing | Thermal receipts and A4/A5 tax invoices from configurable templates | Must | 2 |
| BIL-08 | Billing | Offline billing | Billing continues without internet and syncs automatically on reconnection (NFR-1) | Must | 2 |
| BIL-09 | Billing | Per-counter invoice series | Each counter issues its own consecutive GST-compliant series (NFR-6, \[R22\]) | Must | 2 |
| BIL-10 | Billing | Shift open and close | Opening cash, closing count against system totals, shift report | Must | 2 |
| BIL-11 | Billing | Credit sales | Sell on credit to registered customers within a set credit limit | Should | 2 |
| BIL-12 | Billing | Touch mode | Large-button layout for touchscreen terminals and tablets | Should | 7 |
| BIL-13 | Billing | Weighing-scale billing | Read weight from a connected scale for loose items | Should | 7 |
| BIL-14 | Billing | Cash drawer and customer display | Open the drawer on payment; show items and totals to the customer | Should | 7 |
| BIL-15 | Billing | Digital bills | Send the bill to the customer on WhatsApp or SMS | Should | 7 |
| INV-01 | Inventory | Item master | Name, barcode, HSN, tax rate, units, MRP, cost, category, brand | Must | 1 |
| INV-02 | Inventory | Units and conversions | Buy in one unit and sell in another (for example box and piece) | Must | 1 |
| INV-03 | Inventory | Multiple godowns | Stock held per location, with transfers between godowns | Must | 3 |
| INV-04 | Inventory | Reorder alerts | Reorder level per item and low-stock alerts | Must | 3 |
| INV-05 | Inventory | Physical stock audit | Count stock, compare with system, post adjustments with reasons | Must | 3 |
| INV-06 | Inventory | Stock valuation | FIFO or weighted-average valuation per company | Must | 4 |
| INV-07 | Inventory | Barcode label printing | Print price and barcode labels for items without manufacturer barcodes | Should | 3 |
| INV-08 | Inventory | Price lists and schemes | Prices by customer group; buy-x-get-y and quantity offers | Should | 3 |
| INV-09 | Inventory | Batch and expiry | Batch, expiry and MRP per batch; earliest-expiry-first selection; expiry alerts | Must | 7 |
| INV-10 | Inventory | Serial and IMEI tracking | Serial number captured at purchase and required at sale | Should | 7 |
| INV-11 | Inventory | Size and colour matrix | One item with variants by size and colour, each with its own stock | Should | 7 |
| PUR-01 | Purchasing | Purchase orders | Raise orders to suppliers and track pending quantities | Must | 3 |
| PUR-02 | Purchasing | Goods receipt | Receive stock against an order, including partial deliveries | Must | 3 |
| PUR-03 | Purchasing | Purchase bills | Record supplier bills with GST; stock and payable posted automatically | Must | 3 |
| PUR-04 | Purchasing | Purchase returns | Return goods to suppliers with a debit note | Must | 3 |
| PUR-05 | Purchasing | Supplier bill import | Import supplier bills from Excel to avoid retyping | Should | 3 |
| PUR-06 | Purchasing | Payables | Supplier ledgers, bill-wise outstanding and ageing | Must | 4 |
| SAL-01 | Sales | B2B tax invoices | Invoices with customer GSTIN and place of supply | Must | 3 |
| SAL-02 | Sales | Credit and debit notes | Issue notes against invoices with correct GST reversal | Must | 3 |
| SAL-03 | Sales | Document conversion | Quotation → sales order → delivery challan → invoice | Should | 3 |
| SAL-04 | Sales | Receivables | Customer ledgers, bill-wise outstanding, ageing and reminders | Must | 4 |
| ACC-01 | Accounting | Chart of accounts | Grouped ledgers with standard groups created at setup | Must | 1 |
| ACC-02 | Accounting | Vouchers | Payment, receipt, contra, journal, sales, purchase, credit and debit note vouchers | Must | 4 |
| ACC-03 | Accounting | Bill-by-bill tracking | Payments and receipts matched to specific bills | Must | 4 |
| ACC-04 | Accounting | Bank reconciliation | Match bank statement entries with book entries | Must | 4 |
| ACC-05 | Accounting | Books and registers | Day book, ledgers, cash book, bank book, trial balance | Must | 4 |
| ACC-06 | Accounting | Financial statements | Profit and loss, balance sheet, cash flow | Must | 4 |
| ACC-07 | Accounting | Multi-company and year close | Several companies per account; financial-year close with carry-forward | Must | 4 |
| ACC-08 | Accounting | Tally export | Export masters and vouchers in Tally XML for the retailer's accountant (\[R32\]) | Must | 4 |
| ACC-09 | Accounting | Cost centres | Tag income and expenses to departments or branches | Could | 7 |
| ACC-10 | Accounting | Cheque management | Record, print and track post-dated cheques | Could | 7 |
| GST-01 | GST | HSN and rate master | HSN/SAC codes with tax rates and effective dates | Must | 1 |
| GST-02 | GST | Audit trail | Non-disableable edit log of every change to the books (\[R23\]) | Must | 1 |
| GST-03 | GST | Tax calculation | CGST, SGST, IGST and cess by place of supply | Must | 2 |
| GST-04 | GST | Return data | GSTR-1 and GSTR-3B data built from posted tax lines, exportable for filing | Must | 3 |
| GST-05 | GST | Composition scheme | Bills of supply and reports for composition dealers | Should | 3 |
| GST-06 | GST | E-invoice | IRN and signed QR generated through a GSP for eligible taxpayers (\[R24\]) | Must | 5 |
| GST-07 | GST | E-way bill | E-way bill generated from the invoice through the GSP | Must | 5 |
| GST-08 | GST | GSTR-2B and IMS reconciliation | Match purchase bills to supplier uploads; record accept, reject or pending (\[R27\]) | Must | 5 |
| GST-09 | GST | TDS and TCS | Deduction and collection at source with reports | Should | 5 |
| PAY-01 | Payments | Dynamic UPI QR | Amount-specific QR on screen and bill; payment confirmed automatically by gateway webhook | Must | 3 |
| PAY-02 | Payments | Payment reminders | Reminders for dues on WhatsApp or SMS | Should | 7 |
| PAY-03 | Payments | Card terminal integration | Send the amount to the card machine and receive the result | Could | 7 |
| CRM-01 | Customers | Customer records | Customer details captured at billing, with purchase history | Must | 2 |
| CRM-02 | Customers | Loyalty points | Earn and redeem points against purchases | Should | 7 |
| CRM-03 | Customers | Campaigns | Send offers to customer segments on WhatsApp using approved templates (\[R31\]) | Could | 7 |
| REP-01 | Reports | Sales and profit | By item, category, brand, customer, cashier and period, with margins | Must | 3 |
| REP-02 | Reports | Stock | Stock summary, movement, ageing, expiry and valuation | Must | 3 |
| REP-03 | Reports | GST reports | Tax summaries by rate, HSN and party | Must | 3 |
| REP-04 | Reports | Export | Every report exportable to Excel and PDF | Must | 3 |
| REP-05 | Reports | Owner dashboard | Today's sales, cash, dues, low stock and staff activity on the web and in the mobile PWA | Should | 7 |
| MST-01 | Multi-store | Branches | Several branches with central masters and branch-level stock | Should | 7 |
| MST-02 | Multi-store | Inter-branch transfers | Transfer stock between branches with tracking in transit | Should | 7 |
| MST-03 | Multi-store | Consolidated reports | Combined sales, stock and accounts across branches | Should | 7 |
| ADM-01 | Administration | Roles and permissions | Owner, manager, accountant and cashier roles with limits on discounts, edits and cost visibility | Must | 1 |
| ADM-02 | Administration | User activity log | Every user action recorded with user, device and time | Must | 1 |
| ADM-03 | Administration | Backup and restore | Automated cloud backups with point-in-time recovery (NFR-7) | Must | 1 |
| ADM-04 | Administration | Device management | Register counters and devices; revoke a lost device remotely | Must | 2 |
| ADM-05 | Administration | Language | Hindi and English interface, switchable per user (NFR-8) | Must | 2 |
| ADM-06 | Administration | Setup wizard | Guided setup of company, GSTIN, invoice formats, printer and first items | Should | 3 |
| ADM-07 | Administration | Data import | Import items, parties and opening balances from Excel and from Tally, Marg and BUSY exports | Should | 3 |
| DMS-01 | DMS | Distributor connector | Two-way sync with distributors' TallyPrime (section 12) | Must | 6 |
| DMS-02 | DMS | Secondary sales and stock visibility | Brand view of distributor sales and stock, mapped to brand SKUs | Must | 6 |
| DMS-03 | DMS | Orders, invoices, schemes and claims | Purchase orders, brand invoices, retailer orders and scheme claims flow without re-entry | Must | 6 |

## 4. How the Retail POS works

The POS works in four stages: a one-time setup, a sale loop at the counter that runs with or without internet, automatic processing in the cloud, and daily, monthly and yearly closing. Every sale and return reaches the books through the same posting step (step 9), so stock, accounts and GST data always agree.

&#91;embedded content: Retail POS process flow · 14 steps in 4 stages, plus returns\]

Steps 4 to 8 run on the counter and do not need internet; the cloud steps start as soon as a bill syncs. The table explains each step.

| Step | What happens | Where | Who | Without internet |
| --- | --- | --- | --- | --- |
| 1. Onboard the business | Company details, GSTIN, financial year, one invoice series per counter, users and roles, printer test | Back office | Owner | Not available |
| 2. Set up masters | Items with HSN, tax rate, units and barcodes; customers and suppliers; opening stock and balances, typed in or imported from Excel, Tally, Marg or BUSY | Back office | Owner or manager | Not available |
| 3. Buy and receive stock | Purchase order, goods receipt and supplier bill. Posting adds the stock, records the supplier payable and the input GST | Back office | Manager | Not available |
| 4. Counter gets masters | The counter pulls changed items, prices, tax rates and customers into its encrypted local database | Counter | Automatic | Uses the last synced copy |
| 5. Scan items to bill | Items added by barcode or name; quantities, discounts and GST (CGST and SGST, or IGST) calculated by place of supply | Counter | Cashier | Works |
| 6. Take payment | Cash, dynamic UPI QR, card, customer credit, or a split across them | Counter | Cashier and customer | Cash, card and credit work; UPI auto-confirmation needs internet, otherwise the cashier confirms manually |
| 7. Save and print | Bill, lines and outbox entry saved in one local transaction with the counter's own invoice number; receipt printed | Counter | Automatic | Works |
| 8. Sync to the cloud | Outbox entries pushed in batches with an idempotency key, so a retry never creates a duplicate | Counter to cloud | Automatic | Waits and resumes on reconnection |
| Returns | Return or exchange against the original bill; a credit note is created and follows steps 7 and 8 | Counter | Cashier | Works |
| 9. Post to the ledgers | The Posting Service writes the sales, tax and payment entries and the stock movement in one database transaction, and records the change in the audit log | Cloud | Automatic | Runs after sync |
| 10. GST compliance | For taxpayers within e-invoicing scope, B2B invoices get an IRN and signed QR through the GSP; an e-way bill is generated where one is required | Cloud | Automatic, reviewed by the accountant | Runs after sync |
| 11. Alerts and messages | Dashboard summaries refreshed, low-stock alerts raised, digital bill sent to the customer | Cloud | Automatic | Runs after sync |
| 12. Close the shift | Cashier counts the cash; the system compares it with expected totals by payment mode and produces the shift report | Counter | Cashier, approved by manager | Works |
| 13. Monthly GST and bank | GSTR-1 and GSTR-3B data prepared; GSTR-2B imported and IMS actions recorded before GSTR-3B is filed; bank reconciliation | Back office | Accountant | Not available |
| 14. Reports and year end | Profit and loss, balance sheet and stock valuation; Tally XML export for the accountant; financial-year close and lock | Back office | Owner or accountant | Not available |

## 5. Requirements

**Functional scope.** Counter billing (barcode, returns, split payments, thermal and A4/A5 printing); inventory (godowns, batches and expiry, serial numbers, variants, stock transfer and audit); purchasing (orders, goods receipt, bills, returns); sales documents (quotation, order, challan, invoice, credit and debit notes); double-entry accounting (vouchers, ledgers, bank reconciliation, financial statements); GST (HSN/SAC, return data, e-invoice, e-way bill, IMS reconciliation); payments; customer management and loyalty; reports; users, roles and audit.

**Non-functional requirements.** Figures marked *target* are acceptance criteria to be proven in Phase 0 and release testing; the reference hardware and load profile will be fixed in the test plan.

| ID | Requirement | Acceptance criterion | Basis |
| --- | --- | --- | --- |
| NFR-1 | Offline billing (Must) | With the network disconnected, the counter creates, prints and stores bills; after reconnection every bill reaches the cloud exactly once | Decision |
| NFR-2 | Counter speed (Must) | Target: bill saved and sent to the printer in under 1 s; item lookup under 50 ms, on the lowest supported counter PC | Decision |
| NFR-3 | Back-office speed (Should) | Target: 95th-percentile response under 300 ms for interactive pages at the agreed load profile | Decision |
| NFR-4 | Tenant isolation (Must) | No query can return another tenant's rows; enforced by the database and checked by automated cross-tenant tests on every build | \[R3\] |
| NFR-5 | Audit trail (Must) | Every creation, change and cancellation in the books is logged with its date, and logging cannot be disabled | \[R23\] |
| NFR-6 | GST invoice numbering (Must) | Numbers are consecutive, at most 16 characters, unique within the financial year | \[R22\] |
| NFR-7 | Recoverability (Must) | Point-in-time recovery of the database; a full restore is tested every month; recovery point and recovery time targets set before launch | Decision |
| NFR-8 | Usability (Must) | A sale can be completed with keyboard and scanner only; interface available in Hindi and English | Decision |
| NFR-9 | Data location (Should) | Production data hosted in an Indian cloud region | Decision (see section 9) |

## 6. Technology decision records

Each record states the choice, the verified facts behind it, and the alternative that was considered.

| # | Decision | Reason and evidence | Alternative considered | Why it was not chosen |
| --- | --- | --- | --- | --- |
| TDR-1 | Laravel 13 on Laravel Octane (FrankenPHP) | Matches the team's primary expertise. Laravel 13 has security support until 17 March 2028 \[R1\]. Octane boots the application once and keeps it in memory for each request, removing per-request framework boot \[R2\] | Node.js or Go backend | Full rewrite of known patterns with no measured performance need; revisit a single endpoint only if profiling shows a bottleneck |
| TDR-2 | PostgreSQL as the primary database | Row security policies let the database itself decide which rows a role may read or modify \[R3\]. The `numeric` type is exact and recommended for money, while `real` and `double precision` are inexact \[R4\]. Constraint triggers can be deferred to the end of the transaction, which allows a "voucher must balance" check after all lines are written \[R5\]. `pg_trgm` indexes accelerate `LIKE`/`ILIKE` searches that are not left-anchored \[R6\] | MySQL 8 / MariaDB | Tenant filtering would then rely only on application-level query scopes (the mechanism stancl/tenancy uses in single-database mode \[R8\]); acceptable fallback, but without a database-level safety net |
| TDR-3 | Single shared database with a `tenant_id` column, stancl/tenancy v3 single-database mode, plus row security policies written in our own migrations | stancl documents single-database tenancy as lower DevOps complexity than database-per-tenant \[R8\]. Its built-in PostgreSQL RLS integration is part of v4 \[R38\], which was available only as a development branch on 11 November 2026 \[R39\], so policies are written directly in SQL migrations | Database per tenant | More databases to create, migrate and back up per customer; kept as an option for large chains |
| TDR-4 | Money stored as integer paise (`bigint`); rates and quantities as `numeric` | Exact arithmetic avoids rounding differences between documents and ledgers \[R4\] | Floating-point columns | Inexact by definition \[R4\] |
| TDR-5 | UUIDv7 primary keys generated by the creating device | UUIDs can be created without central coordination, which offline counters need; non-time-ordered UUIDs (v4) have poor index locality, while UUIDv7 is time-ordered \[R9\]. Laravel's `HasUuids` trait generates UUIDv7 from Laravel 12 onward \[R10\] | Auto-increment integers | Offline counters cannot coordinate a shared sequence |
| TDR-6 | Tauri 2 for the counter application | Tauri uses the operating system's web view instead of bundling a browser engine; a minimal Tauri app can be under 600 KB \[R11\]. Electron embeds Chromium and Node.js in its binary \[R12\]. Tauri's updater requires signed updates and this cannot be disabled \[R13\] | Electron | Larger installer and runtime footprint on shop PCs; retained as fallback if web-view differences cause problems (validated in Phase 0) |
| TDR-7 | SQLite with FTS5 and SQLCipher on the counter | FTS5 provides full-text search and ships in the SQLite amalgamation since version 3.9.0 \[R14\]. SQLCipher encrypts the entire database file with 256-bit AES; its maintainers report 5–15% overhead on many operations \[R15\] | Plain unencrypted SQLite | Bills and customer data would sit unencrypted on shop PCs |
| TDR-8 | Inertia.js with React for the back office | Inertia builds single-page apps while routing, controllers, middleware and authentication stay in Laravel, with no separate API \[R16\]. React components are reused in the Tauri counter | Livewire | Each Livewire action is a network request to the server \[R17\], so its components cannot run at an offline counter |
| TDR-9 | Laravel Sanctum for authentication | Sanctum provides cookie-session authentication for first-party SPAs and API tokens for mobile apps and devices; tokens are hashed with SHA-256 before storage \[R18\] | Laravel Passport (OAuth2 server) | No third-party OAuth clients are planned |
| TDR-10 | Redis with Laravel Horizon for queues | Horizon provides code-driven worker configuration and monitoring of job throughput, runtime and failures for Redis queues \[R19\] | Database queue driver | No built-in dashboard or per-queue metrics |
| TDR-11 | Go for the DMS connector | Go's `x/sys/windows/svc` package provides what is required to build a Windows service \[R20\]; Go programs compile to a single statically linked binary with no runtime to install \[R21\] | Node.js or .NET service | Requires a runtime on the distributor's PC or a heavier installer |
| TDR-12 | Progressive Web App (PWA) for mobile in the initial phase | **Decision:** a PWA is built from one codebase for all platforms, can be installed on the device like an app, and can work offline using service workers \[R41\]. Home Screen web apps on iOS and iPadOS 16.4 and later can receive push notifications \[R42\]. It reuses the back-office React and TypeScript code and ships without app-store releases. Known limit: Web Bluetooth is supported in Chrome for Android but not in Safari or on iOS \[R43\], so Bluetooth receipt printing from the PWA works on Android only | Native app (React Native or Flutter) from the start | Deferred, not rejected: a native React Native app is built only if a required device capability is unavailable to the PWA (such as Bluetooth printing on iOS) or app-store presence becomes a requirement |
| TDR-13 | Modular monolith | **Decision:** one Laravel application with domain modules (Billing, Inventory, Accounting, Tax, Sync, DMS). The Posting Service needs one database transaction across modules, which a monolith provides directly | Microservices | Cross-service transactions and extra operational overhead without a current scaling need |

## 7. Data architecture

**Decision:** every business document is posted by one Posting Service, inside one database transaction, into two ledgers: an accounting ledger (money) and a stock ledger (quantity). Reports read the ledgers, never the source documents, so every report agrees with the books.

**Tenancy hierarchy.** Tenant (the customer account) → company (one GSTIN, its own financial years) → branch → godown. Every tenant-owned row carries `tenant_id`; row security policies restrict each connection to its tenant \[R3\].

| Area | Core tables | Rule |
| --- | --- | --- |
| Masters | `items`, `item_variants`, `units`, `hsn_codes`, `tax_rates` (with `effective_from`), `parties`, `price_lists` | Tax rate is resolved by document date, so a rate change never alters past documents |
| Documents | `sales_invoices`, `purchase_bills`, `credit_notes`, `debit_notes`, `quotations`, `orders`, `challans`, `stock_transfers` and their line tables | States: draft → posted → cancelled. A posted document is never edited; corrections are made by a reversing document |
| Accounting ledger | `accounts` (grouped chart of accounts), `vouchers`, `voucher_lines` | Debits equal credits per voucher, enforced by a deferred constraint trigger at commit \[R5\] |
| Stock ledger | `stock_moves` (item, batch, serial, godown, quantity in or out, cost) | On-hand stock is the sum of moves; valuation method (FIFO or weighted average) is a company setting |
| Batches and serials | `batches` (expiry, MRP), `serials` | Earliest-expiry selection for pharmacy; mandatory serial at sale for serialised items |
| Tax | `tax_lines` per document line (CGST, SGST, IGST, cess), `einvoice_records`, `ewaybills` | GST return data is built from stored `tax_lines`, not recalculated |
| Reconciliation | `gstr2b_imports`, `ims_actions` | Purchase bills matched to supplier-reported invoices before input tax credit is claimed |
| Audit | `audit_log` (append-only) | See section 9 |
| Summaries | `daily_item_sales`, `ledger_balances` | Refreshed by queued jobs after posting; serve dashboards and fast reports |

**Money and identifiers.** Amounts are integer paise; rates and quantities are `numeric` \[R4\]. Primary keys are UUIDv7, generated on the device that creates the record \[R9\], using Laravel's `HasUuids` trait on the server \[R10\].

**Financial-year locking.** **Decision:** once a period is closed, posting into it is blocked; corrections are posted in the open period as adjustment vouchers.

**Growth.** When `voucher_lines`, `stock_moves` or `audit_log` grow large, they will be range-partitioned by financial year so that queries filtered by date skip irrelevant partitions \[R7\]. The trigger for partitioning is measured table size and query time, recorded in monitoring.

## 8. Offline counter and synchronisation

**Decision:** the counter's local SQLite database is the system of record for the bills it creates; the cloud is the system of record for everything else. Billing never waits for the network.

**Data held on the counter:** items, prices, tax rates, batches, customers and a stock snapshot (pulled from the cloud), plus every bill made at that counter (pushed to the cloud). The file is encrypted with SQLCipher \[R15\].

**Synchronisation sequence**

1. The cashier saves a bill. The bill, its lines and an `outbox` entry are written to SQLite in one local transaction; the receipt is then printed.
2. A background worker sends outbox entries to `POST /sync/push` in batches over HTTPS. Each entry carries its UUID as an idempotency key, so a retried request never creates a duplicate.
3. The server posts each bill through the Posting Service and returns an acknowledgement; the counter marks the entry as synced.
4. The counter calls `GET /sync/pull?since=<cursor>` to fetch changed masters (items, prices, tax rates) and applies them locally.
5. Without connectivity, steps 2–4 pause and resume automatically; the counter displays the number of bills waiting to sync.

**GST invoice numbering offline.** CGST Rule 46(b) requires a consecutive serial number of at most sixteen characters, in one or multiple series, using letters, numerals, hyphen and slash, unique for a financial year \[[R22](https://taxinformation.cbic.gov.in/content/html/tax_repository/gst/rules/cgst_rules/active/chapter6/rule46_v1.00.html)\]. **Decision:** because multiple series are permitted, each counter receives its own series, for example `C2/26-27/00042` (14 characters). Two offline counters can never issue the same number, and no server round-trip is needed.

**Conflict rules (Decisions)**

- **Stock:** two offline counters may sell the last unit. The sale is accepted, stock may go negative, and the back office flags the item for review.
- **Masters and prices:** the cloud version always wins; counters only read them.
- **Bills:** cannot conflict, because each counter creates only its own.

**Multiple counters in one shop.** A later release may let one counter act as a local hub on the shop network so other counters see live stock without internet. This is not part of the first release.

## 9. Security and compliance

Security rests on three layers: tenant isolation enforced by the database, an audit log that cannot be switched off, and least-privilege access for every user and device.

| Area | Control | Basis |
| --- | --- | --- |
| Tenant isolation | Row security enabled on every tenant table; the application role cannot bypass it; with row security enabled and no applicable policy, PostgreSQL denies access by default | \[R3\] |
| Audit trail | `audit_log` records user, device, timestamp, action and old and new values for every create, change and cancel on books of account. The application's database role has INSERT only on this table, and each row stores a hash of the previous row so tampering is detectable. There is no setting to disable it | \[R23\] |
| No hard deletes | Posted documents are cancelled with reversing entries | Decision |
| Authentication | Owners and accountants sign in with password plus TOTP second factor; cashiers use a PIN on a registered counter; sessions expire when idle | Decision |
| API tokens | Each counter, mobile device and DMS connector holds its own revocable Sanctum token; tokens are stored as SHA-256 hashes | \[R18\] |
| Authorisation | Role-based permissions (owner, manager, accountant, cashier) with limits such as maximum discount, bill edit window and visibility of cost and margin | Decision |
| Data in transit | HTTPS on every connection | Decision |
| Data at rest | Encrypted database disks and backups; GSP and payment credentials encrypted at application level; counter database encrypted with SQLCipher | \[R15\] |
| Software updates | Counter updates are signed; the Tauri updater refuses unsigned updates and this check cannot be disabled | \[R13\] |
| Backups | Point-in-time recovery for PostgreSQL, nightly encrypted off-site copies, monthly restore test | Decision |

**Statutory obligations**

- **Audit trail.** Since 1 April 2023, every company keeping books in accounting software must use software that records an audit trail of each transaction, keeps an edit log with the date of each change, and cannot have the audit trail disabled. Proprietorships and LLPs fall outside that rule, but CGST Rule 56(15) has required an edit and delete log for electronic records since 1 July 2017 \[[R23](https://taxguru.in/company-law/audit-trail-compliance-rule-3-1-rule-11-practitioners-guide.html)\].
- **Personal data.** The Digital Personal Data Protection Act, 2023 (Act No. 22 of 2023) governs the processing of digital personal data \[R29\]. The DPDP Rules, 2025 were notified on 13 November 2025 and are being implemented in stages \[R30\]. Customer names, phone numbers and addresses held by retailers are personal data, so the product will support access, correction and deletion requests.
- **Hosting location.** **Decision:** production data is hosted in an Indian cloud region for customer assurance. This document does not claim that the DPDP Act mandates local storage.

## 10. Performance engineering

The largest gain is architectural: the counter makes no network call to bill (section 8). The remaining measures keep hot paths short and move slow work off the request path. All targets in section 5 are verified by measurement before release.

| Area | Measure | Basis |
| --- | --- | --- |
| Counter search | Item names indexed with SQLite FTS5; barcodes in a unique index | \[R14\] |
| Counter printing | Receipts sent to the printer as raw ESC/POS commands through a Tauri plugin, bypassing the browser print dialog | Decision |
| Application server | Octane keeps Laravel booted between requests | \[R2\] |
| Sync API | Bills pushed in batches rather than one request per bill | Decision |
| Database indexes | Composite indexes beginning with `tenant_id` on hot tables; trigram indexes for name search in the back office | \[R6\] |
| Large tables | Range partitioning by financial year when size warrants, so date-filtered queries skip partitions | \[R7\] |
| Reports | Dashboards read summary tables refreshed by queued jobs; large exports run in the background and are delivered as downloads | Decision |
| Caching | Per-tenant masters (tax rates, settings, permissions) cached in Redis and invalidated on change | Decision |
| Verification | Load tests of the sync and report endpoints, plus a counter benchmark on the lowest supported PC, before each major release | Decision |

## 11. External integrations

**Decision:** every external service sits behind an interface in an `Integrations` module and is called from queue jobs, so providers can be replaced and a slow portal never delays billing.

| Integration | Approach | Verified context |
| --- | --- | --- |
| E-invoice (IRN and signed QR) | Through a GST Suvidha Provider (GSP) API, behind one adapter interface | E-invoicing applies to taxpayers whose aggregate turnover exceeded ₹5 crore in any financial year since 2017-18 \[R24\]. A reduction to ₹2 crore had been proposed but was not notified as of June 2026 \[R25\]. The 57th GST Council meeting on 8 October 2026 recommended extending e-invoicing to reverse-charge supplies from unregistered persons and to imports of services \[R26\]. The threshold is therefore stored as configuration, not code |
| Why a GSP | GSPs are intermediaries authorised by GSTN to provide e-invoice API access; direct IRP integration is restricted by turnover and requires a sandbox test report to GSTN \[R28\]. Published sources state the direct-access threshold differently, so it is not relied on here | \[R28\] |
| E-way bill | Generated through the same GSP adapter from the invoice data | Decision |
| GSTR-1 and GSTR-3B | Return data built from stored `tax_lines` and reconciled with the books before filing | Decision |
| GSTR-2B and IMS | Import GSTR-2B, match purchase bills, record accept, reject or pending actions | The Invoice Management System has been mandatory for every regular GSTR-3B filer since 1 April 2026 \[R27\] |
| Payments | Dynamic UPI QR and payment-gateway webhooks to mark bills paid; provider selected in Phase 0 | Decision |
| WhatsApp | WhatsApp Business Platform Cloud API for bills, reminders and owner summaries | Template messages generally require approval and are the only type that can be sent outside a customer service window \[R31\] |
| Tally export | Masters and vouchers exported in Tally XML so the retailer's accountant can import them | TallyPrime accepts XML over HTTP and file-based XML imports \[R32\] |
| Data import | Excel templates and importers for Tally, Marg and BUSY exports | Decision |
| Printers and peripherals | ESC/POS receipt printers, label printers, weighing scales and cash drawers through Tauri plugins (USB, serial, LAN) | Decision; hardware compatibility list built in Phase 0 |

### Third-party services and build-or-buy

Nine external services and products are used. Four cannot be built in-house because they depend on a government body, regulator or platform owner; payments can be built in part; three could be self-hosted but are bought first to save effort; and Tally is replaced rather than rebuilt. Open-source components that run on our own servers (Laravel, PostgreSQL, Redis, Tauri, SQLite, Go) are not counted as third-party services.

| Service | Used for | Third-party provider | Can it be built natively? | Basis |
| --- | --- | --- | --- | --- |
| GST Suvidha Provider (GSP) | E-invoice IRN and QR, e-way bill (GST-06, GST-07) | GSTN-authorised intermediary | **No.** GSPs are intermediaries authorised by GSTN \[R44\]. Direct IRP API access is limited by turnover-based eligibility and GSTN onboarding of the taxpayer itself \[R28\], which does not fit a product serving many small retailers | \[R28\], \[R44\] |
| Payment gateway or aggregator | Automatic UPI payment confirmation, card payments (PAY-01, PAY-03) | Bank or RBI-authorised payment aggregator | **Partly.** UPI QR codes are standard UPI links carrying payee address, name, amount and transaction reference, which the product generates itself \[R46\]; without a gateway the cashier confirms receipt manually. Automatic confirmation requires a bank or payment aggregator, and a non-bank aggregator must hold RBI authorisation \[R45\], so this is integrated, not built | \[R45\], \[R46\] |
| WhatsApp Business Platform (Cloud API) | Digital bills, reminders, campaigns (BIL-15, PAY-02, CRM-03) | Meta | **No.** Business messaging on WhatsApp is provided through Meta's platform, with templates subject to approval \[R31\]. In-house alternative: email | \[R31\] |
| SMS gateway | One-time passwords and reminder fallback | Telecom aggregator | **No.** Commercial SMS to Indian numbers requires the sender's entity, headers and templates to be registered on the operators' DLT platform \[R47\] | \[R47\] |
| Push notification services | PWA notifications to owners | Apple and browser vendors | **No.** On iOS, Web Push for Home Screen web apps runs on Apple Push Notification service \[R42\] | \[R42\] |
| Cloud hosting | Servers, managed PostgreSQL, object storage | Cloud provider (Indian region) | **Yes, technically.** The whole stack is open-source and runs on any server. **Decision:** rent cloud servers to avoid running hardware | Decision |
| Error monitoring (Sentry) | Error and performance tracking (section 13) | Sentry | **Yes.** Sentry can be self-hosted on our own servers without a licence fee; its licence forbids reselling it as a service \[R48\]. **Decision:** use the hosted service first, self-host if cost requires | \[R48\] |
| CI/CD (GitHub Actions) | Automated build, test and deploy | GitHub | **Yes.** Can be replaced by a self-hosted CI server. **Decision:** use the hosted service | Decision |
| TallyPrime (DMS only) | Distributor accounting that the connector syncs with | Tally Solutions, installed by the distributor | **Replaceable, not rebuilt.** Distributors who move to this product's own accounting use Native mode instead (section 12) | Decision |

## 12. Distributor Management System (DMS)

The DMS is a module of the same Laravel application. It gives a brand visibility of secondary sales and stock at its distributors and moves purchase orders and invoices between the brand's system and each distributor's Tally without manual entry. Most DMS platforms for Indian distributors sit above Tally and sync data into it rather than replacing it \[[R36](https://www.aiaccountant.com/blog/distribution-management-software-india)\]; this design follows the same model, keeping the distributor's books in Tally.

**Users**

- **Brand (principal):** maintains SKUs, prices and schemes; views secondary sales, stock and claims across distributors; receives purchase orders.
- **Distributor:** continues billing retailers in Tally (or in this product); receives brand invoices and orders automatically.
- **Field sales and retailers:** place orders from a mobile app, routed to the correct distributor.

**Connection modes**

| Mode | Data path | Use |
| --- | --- | --- |
| Native | The distributor bills in this product; the DMS reads its ledgers directly | Distributors willing to move off Tally |
| Tally connector | A Windows service on the distributor's PC reads and writes TallyPrime through its local interface and syncs with the cloud | Distributors who remain on Tally |

&#91;embedded content: DMS data flow · brand, cloud, connector, distributor Tally\]

The connector talks to Tally only on the distributor's own PC and reaches the cloud over outbound HTTPS, so no Tally port is exposed to the internet.

**Tally connector design**

| Aspect | Design | Basis |
| --- | --- | --- |
| Interface | TallyPrime's HTTP server (default port 9000) accepts XML requests from external applications while TallyPrime is running; the same interface supports imports | \[R32\] |
| JSON | JSON integration is supported from TallyPrime Release 7.0; each request structure must be checked against the installed release. XML is the default; JSON is used where Release 7.0 or later is detected | \[R33\] |
| Polling | TallyPrime exposes no REST API and no webhooks, so the connector polls on a schedule | \[R35\] |
| Change detection | Tally assigns a Creation ID when a voucher is created and a new Alteration ID each time it is altered. The connector stores the last Alteration ID seen per company and requests newer vouchers | \[R34\]; field availability through XML to be confirmed in Phase 0 |
| Deletions | Tally's synchronisation guidance asks users to cancel rather than delete synchronised vouchers, and to delete at both ends if a voucher was deleted. Deletions therefore cannot be relied on to propagate, so the connector runs a periodic per-period reconciliation of voucher GUIDs to detect them | \[R34\] |
| Writes | Purchase vouchers from brand invoices, purchase orders, sales orders from retailer apps, and new masters. Tally's import offers to overwrite a voucher when one with the same GUID exists; re-sent vouchers keep their GUID with that option enabled, so a retry updates rather than duplicates | \[R34\] |
| Access control | Tally's documentation states that authentication must be enforced by a component placed before TallyPrime. TallyPrime's port stays bound to the local machine and the connector is its only client | \[R33\] |
| Packaging | Go Windows service, single executable, self-updating | \[R20\], \[R21\] |
| Supported versions | TallyPrime Release 2.0 and later. One DMS vendor supports only TallyPrime 2 and above and advises against Tally ERP 9 because of GST discrepancies | \[R37\] |
| BUSY | Integration method not yet verified; file-based export and import until a direct method is confirmed | Open item, section 15 |

**DMS data (cloud)**

| Table | Purpose |
| --- | --- |
| `distributors`, `distributor_brand_links` | Network, territories and credit limits; one distributor may serve several brands |
| `sku_mappings` | Distributor's Tally item name mapped to the brand's SKU code; the basis of every DMS report |
| `secondary_sales`, `distributor_stock` | Normalised from Tally vouchers and stock summaries |
| `primary_orders`, `primary_invoices` | Purchase orders from distributor to brand, and the brand's invoices |
| `retailer_orders`, `outlets`, `beats` | Orders from field sales and retailer apps |
| `schemes`, `claims` | Brand offers and the distributor claims they generate |

**Synchronisation flows**

1. **Secondary sales:** a distributor bills a retailer in Tally → the connector reads the voucher → the DMS maps items to brand SKUs → the brand dashboard updates.
2. **Stock and replenishment:** stock summaries sync → the DMS proposes a reorder against target stock → the distributor approves the purchase order.
3. **Purchase order:** the approved order goes to the brand's ERP as a sales order (API, CSV or SFTP) and into the distributor's Tally as a Purchase Order voucher.
4. **Brand invoice:** the brand's invoice arrives in the DMS → the connector creates the matching purchase voucher, with GST lines, in the distributor's Tally.
5. **Retailer order:** an order from the field app is routed to the distributor → the connector creates a Sales Order voucher in Tally for billing.
6. **Schemes and claims:** secondary sales are checked against active schemes → claims are raised and settled through credit notes on both sides.

**Data segregation.** A distributor that serves several brands must not have one brand's data visible to another, a concern DMS vendors address explicitly \[R37\]. **Decision:** brand access is filtered to that brand's SKUs and documents, each connector holds its own revocable token, and every write is recorded in the audit log.

**Market context.** Established DMS vendors in Indian FMCG include Botree, Bizom, Salesworx and FieldAssist \[R40\]. One published comparison lists per-distributor SaaS pricing between ₹1,000 and ₹5,000 per month across the vendors it reviewed; these are third-party indicative figures, not vendor quotes \[R36\].

## 13. Infrastructure and operations

**Decision:** start on the smallest setup that meets section 5 and scale in defined stages. Each move to the next stage is triggered by measured load, not by customer count, and the same Docker images run in every environment.

| Stage | Setup | Move on when monitoring shows |
| --- | --- | --- |
| Launch | One server in an Indian region: FrankenPHP with Octane, PostgreSQL, Redis and Horizon workers under Docker Compose; nightly encrypted off-site backups | Sustained CPU or database saturation during peak billing hours, or NFR-3 missed |
| Growth | Managed PostgreSQL with point-in-time recovery and a read replica for reports; two or more application servers behind a load balancer; separate Redis | Sync or report load exceeds one database primary |
| Scale | Dedicated databases for large chains; partitioned ledgers; separate worker pools for GSP and WhatsApp jobs | Enterprise customers require isolation, or queue latency breaches targets |

**Delivery pipeline.** Every push runs code style (Pint), static analysis (PHPStan), tests (Pest) and the front-end build; tagged releases deploy with an Octane worker reload.

**Counter releases.** Signed updates through the Tauri updater \[R13\], released to a subset of shops first, with a server-side minimum version so outdated counters cannot sync incompatible data.

**Monitoring.** Error and performance tracing (Sentry), uptime checks on the API and sync endpoints, Horizon alerts on failed GSP and WhatsApp jobs \[R19\], and a per-tenant alert when a counter has not synced for longer than a set period.

**Environments.** Local, staging with anonymised data, and production. GSP integrations use the provider's sandbox outside production; GSTN provides an e-invoice API sandbox for integration testing \[R28\].

## 14. Delivery plan

Phases are sequenced so that every later feature posts through the ledgers and sync built first. Durations are deliberately not stated: they will be estimated after Phase 0, once the technical unknowns in section 15 are resolved.

| Phase | Scope | Exit criteria |
| --- | --- | --- |
| 0. Technical validation | Spikes: ESC/POS printing and web-view behaviour in Tauri on the lowest supported Windows PCs; row-security performance under load; Tally XML read and write, including Alteration ID retrieval, on TallyPrime 2.0 and the latest release; GSP sandbox e-invoice round trip; payment provider shortlist | Each spike has a written result; open items in section 15 closed or re-planned; phase estimates produced |
| 1. Foundation | Tenancy with row security, authentication and roles, masters, Posting Service, accounting and stock ledgers, audit log | Cross-tenant tests pass; every posted document balances; audit log cannot be modified by the application role |
| 2. Counter release | Tauri app, encrypted SQLite, billing screen, printing, barcode, per-counter invoice series, outbox sync, returns | NFR-1, NFR-2, NFR-6 and NFR-8 met in test |
| 3. Back-office release | Purchases, stock reports, GST invoice formats, GSTR-1 and GSTR-3B data, setup wizard, Excel import | A pilot retailer runs a full month of trading; return data reconciles with the books |
| 4. Accounting depth | Vouchers, ledgers, bank reconciliation, financial statements, financial-year close, Tally XML export | A chartered accountant signs off trial balance, P&L and balance sheet for the pilot month |
| 5. Compliance | GSP adapter for e-invoice and e-way bill, GSTR-2B and IMS reconciliation, TDS/TCS | Production e-invoices generated through the GSP; an IMS cycle completed for a pilot |
| 6. DMS | Go connector, SKU mapping, secondary-sales sync, purchase-order and invoice flows, schemes and claims | One brand and its pilot distributors run end-to-end for a full month without manual re-entry |
| 7. Verticals and growth | Pharmacy batches and expiry, size–colour matrix, IMEI, weighing scales, multi-store, loyalty, WhatsApp, owner PWA | Defined per feature |

## 15. Risks and open decisions

| Risk or unknown | Impact | Mitigation |
| --- | --- | --- |
| System web views differ by operating system and version | Rendering or printing defects on some counter PCs | Phase 0 test on the lowest supported Windows PCs; Electron kept as fallback (TDR-6) |
| Alteration ID not available through XML export as expected | DMS cannot sync incrementally | Phase 0 Tally spike; fall back to date-range reads with GUID comparison |
| Tally XML or JSON behaviour changes between releases | Connector breaks after a Tally update | Supported-version list; regression suite per TallyPrime release \[R33\] |
| E-invoice threshold or scope changes | Feature needed by more customers sooner | Threshold held as configuration; GSP adapter built before it is mandatory for the customer base \[R25\], \[R26\] |
| Row security adds query overhead | Slower reports | Phase 0 load test; indexes beginning with `tenant_id` |
| Single-database tenancy for a very large customer | Noisy-neighbour load | Move that tenant to a dedicated database (TDR-3) |
| Personal-data obligations under the DPDP Rules | Compliance gaps | Legal review of the Rules before launch \[R30\] |
| PWA device limits, such as no Web Bluetooth on iOS | Bluetooth receipt printing from iPhones not possible in the PWA | Network or Android-based printing for mobile billing; native app only if a pilot shows it is required (TDR-12) \[R43\] |

**Open decisions**

- [ ] PostgreSQL or MariaDB (TDR-2): PostgreSQL is recommended; MariaDB is the team's current production database.
- [ ] Tauri or Electron (TDR-6), decided by the Phase 0 printing and web-view spike.
- [ ] GSP selection: compare API coverage, pricing, sandbox quality and support.
- [ ] Payment provider for dynamic UPI QR and webhooks.
- [ ] Hosting provider and Indian region.
- [ ] BUSY integration method for the DMS.
- [ ] Reference hardware and load profile for the section 5 targets.
- [ ] Recovery point and recovery time objectives (NFR-7).

## 16. References

All sources were checked on 20 November 2026. Official documentation and government sources are used wherever available; third-party sources are marked as such.

| Ref | Source | Publisher (type) |
| --- | --- | --- |
| R1 | [Laravel 13 release notes](https://laravel.com/docs/13.x/releases.md) | Laravel (official) |
| R2 | [Laravel Cloud: Compute (Octane)](https://cloud.laravel.com/docs/compute.md) | Laravel (official) |
| R3 | [CREATE POLICY, PostgreSQL 17 documentation](https://manpages.opensuse.org/Tumbleweed/postgresql17/CREATE_POLICY.7pg17.en.html) | PostgreSQL (official text, openSUSE mirror) |
| R4 | [Numeric types](https://www.postgresql.org/docs/19/datatype-numeric.html) | PostgreSQL (official) |
| R5 | [CREATE CONSTRAINT TRIGGER](https://www.postgresql.org/docs/9/sql-createconstraint.html) | PostgreSQL (official) |
| R6 | [pg\_trgm](https://postgresql.org/docs/current/pgtrgm.html) | PostgreSQL (official) |
| R7 | [Postgres table partitioning](https://enterprisedb.com/blog/postgres-table-partitioning) | EDB (vendor) |
| R8 | [Single-database tenancy](https://tenancyforlaravel.com/docs/v3/single-database-tenancy) | stancl/tenancy (official) |
| R9 | [RFC 9562: Universally Unique IDentifiers](https://rfc-editor.org/rfc/rfc9562.html) | IETF (standard) |
| R10 | [Laravel upgrade guide: Models and UUIDv7](https://laravel.com/docs/upgrade) | Laravel (official) |
| R11 | [What is Tauri?](https://v2.tauri.app/start/) | Tauri (official) |
| R12 | [What is Electron?](https://electronjs.org/docs/) | Electron (official) |
| R13 | [Tauri updater plugin](https://v2.tauri.app/plugin/updater/) | Tauri (official) |
| R14 | [SQLite FTS5 extension](https://sqlite.org/fts5.html) | SQLite (official) |
| R15 | [SQLCipher repository](https://github.com/sqlcipher/sqlcipher) | Zetetic (official) |
| R16 | [Inertia.js](https://inertiajs.com/) | Inertia (official) |
| R17 | [Livewire 3 actions](https://livewire.laravel.com/docs/3.x/actions) | Livewire (official) |
| R18 | [Laravel Sanctum](https://laravel.com/docs/master/sanctum) | Laravel (official) |
| R19 | [Laravel Horizon](https://github.com/laravel/horizon) | Laravel (official) |
| R20 | [x/sys/windows/svc source](https://go.googlesource.com/sys.git/+/master/windows/svc/service.go) | Go project (official) |
| R21 | [Golang hosting: single binary](https://fly.io/learn/golang-hosting/) | Fly.io (third party) |
| R22 | [CGST Rule 46: Tax invoice](https://taxinformation.cbic.gov.in/content/html/tax_repository/gst/rules/cgst_rules/active/chapter6/rule46_v1.00.html) | CBIC (government) |
| R23 | [Audit trail compliance: Rule 3(1) and Rule 11(g)](https://taxguru.in/company-law/audit-trail-compliance-rule-3-1-rule-11-practitioners-guide.html) | Taxguru (third party) |
| R24 | [What changed in e-invoicing compliance in 2026](https://tallysolutions.com/business-guides/what-changed-in-e-invoicing-compliance-in-2026/) | Tally Solutions (vendor) |
| R25 | [E-invoicing in India 2026](https://www.accountune.com/e-invoicing-compulsory-india-small-business-2026) | Accountune (third party) |
| R26 | [57th GST Council: e-invoicing extension](https://lookuptax.com/tax-changes/india/gst-council-57-einvoicing-extension) | Lookuptax (third party) |
| R27 | [GST Invoice Management System](https://www.legalraasta.com/blog/gst-invoice-management-system-ims/) | LegalRaasta (third party) |
| R28 | [Modes of API integration for e-invoicing](https://cleartax.in/s/e-invoicing-api-integration-modes) | ClearTax (third party) |
| R29 | [Digital Personal Data Protection Act, 2023](https://www.indiacode.nic.in/bitstream/123456789/22037/2/a2023-22.pdf) | India Code (government) |
| R30 | [DPDP Rules, 2025 notified](https://nishithdesai.com/default.aspx?id=15473) | Nishith Desai Associates (law firm) |
| R31 | [About the WhatsApp Business Platform](https://developers.facebook.com/documentation/business-messaging/whatsapp/about-the-platform/?locale=en_US) | Meta (official) |
| R32 | [Integration using XML](https://help.tallysolutions.com/developer-reference/integration-capabilities/method-specific-integration/xml/) | Tally Solutions (official) |
| R33 | [TallyPrime tunnel-based integration and JSON support](https://help.tallysolutions.com/?p=194511) | Tally Solutions (official) |
| R34 | [Synchronisation in TallyPrime: FAQ](https://help.tallysolutions.com/synchronise-data/synchronisation-faq-tally/) | Tally Solutions (official) |
| R35 | [Tally API integration guide](https://www.aiaccountant.com/blog/tally-api-integration-guide) | AI Accountant (third party) |
| R36 | [Distribution management software in India](https://www.aiaccountant.com/blog/distribution-management-software-india) | AI Accountant (third party) |
| R37 | [FieldAssist integrates Tally with its DMS](https://fieldassist.in/?p=46948) | FieldAssist (vendor) |
| R38 | [Postgres RLS (stancl/tenancy v4)](https://tenancy-v4.pages.dev/postgres-rls) | stancl/tenancy (official) |
| R39 | [Laravel multi-tenancy packages compared](https://raw.githubusercontent.com/the-erag/laravel-saas-starter-kit-docs/main/blog/laravel-multi-tenancy-packages.md) | Erag (third party) |
| R40 | [DMS reconciliation in Indian FMCG](https://www.terra-insight.com/insights/dms-distributor-management-system-reconciliation-fmcg/) | Terra Insight (third party) |
| R41 | [Progressive web apps](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps) | MDN Web Docs (reference) |
| R42 | [Web Push for Web Apps on iOS and iPadOS](https://webkit.org/blog/13878/web-push-for-web-apps-on-ios-and-ipados/) | WebKit (official) |
| R43 | [Web Bluetooth API browser support](https://caniuse.com/mdn-api_bluetooth) | Can I use (compatibility data from MDN) |
| R44 | [Choosing an e-invoicing integration type](https://www.mastersindia.co/gst/how-can-you-decide-which-type-of-e-invoicing-integration-to-opt-for/) | Masters India (GSP, vendor) |
| R45 | [Master Direction on Regulation of Payment Aggregator (PA)](https://www.rbi.org.in/Scripts/NotificationUser.aspx?Id=12896&Mode=0) | Reserve Bank of India (regulator) |
| R46 | [UPI circular 18/2016-17: QR parameters for merchants](https://www.npci.org.in/PDF/npci/upi/circular/2017/Circular18_BankCompliances_to_enbaleUPIMerchantecosystem_0.pdf) | NPCI (official) |
| R47 | [TRAI regulations on commercial communications (DLT)](https://docs.exotel.com/messaging-apis/trai-regulations-on-commercial-communications-dlt-portal-sms-in-india) | Exotel (third party) |
| R48 | [Self-hosted Sentry](https://docs.sentry.io/server/installation/docker) | Sentry (official) |
