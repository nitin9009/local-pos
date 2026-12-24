# 0045. Adding companies and branches

- Status: Accepted
- Date: 2026-12-24
- Deciders: Nitin (product owner)
- Relates to: ADRs 0004 and 0018 (roles and permissions), 0014 (tenancy), 0025 (settings), 0026 (GST states), 0031 (accounts and the books), 0032 (the stock ledger)

## Context

Each GSTIN is a company, with its own chart of accounts, financial years, invoice series and branches (ADR 0031). `CompanyService::create` and `createBranch` have existed since the setup wizard. The wizard sets up only the first company and its first branch, so a business had no way to add a second GSTIN or another branch. The staging test of S7b-2 needed a second company (the GST cutoff test) and was blocked.

## Decision

1. **A Companies and branches page** (`/companies`, `can:companies.view`). It lists the companies the user may see: each one is checked with `companies.view` at that company, so an Accountant of one company sees only it. For each company it shows the GSTIN, state, the day the books begin and the branches.
2. **Adding a company** needs `companies.manage` for the whole business (`CompanyService::canCreate`). It goes only through `CompanyService::create`, which audits `company.created`, installs the chart of accounts and opens the financial years.
   - The books begin on the first day of the current financial year by default (1 April 2026 from 1 April 2026 to 31 March 2027), or on a chosen day from 1 April 2017 to the end of this financial year.
   - **A GSTIN decides the state.** The form sends no state with a GSTIN, and the service takes the GSTIN's first two digits. The GSTIN's check character must be right. A state can't be changed away from the GSTIN's (the existing `companies_gstin_state_check`).
   - **One company per GSTIN in a business,** archived ones included (`companies_tenant_id_gstin_unique`). This is now also checked first, with the refusal under the GSTIN.
   - **No new company is in a foreign country (96) or Other Territory (97).** 96 was already refused (place of supply only). 97 is refused for new companies only (`CompanyService::NOT_FOR_NEW_COMPANIES`). A company that already has it keeps it, and parties may still be in 97. Without a GSTIN, the state is chosen from real states and union territories only.
3. **Adding a branch** needs `branches.manage` at the company, through `createBranch`, which audits `branch.created` and makes the main godown (ADR 0032). A code the company already has is refused under the code. The service's refusals now name the wizard's fields (`branch_name`, `branch_code`).
4. **Nothing is changed or archived on this page.** A company's name, legal name, GSTIN and state stay in Business settings → Business profile (ADR 0035 §10). Archiving companies and branches is left for later.
5. **A new company starts with no settings of its own.** It resolves every setting from the whole business, then the platform default (ADR 0025). A company-only setting, such as `shifts.petty_expense_accounts`, starts at its default (none). Its counters number in their own series (`DocumentNumbering`), so its first counter's first bill is `…/00001`.
6. **Rights in existing businesses.** The Admin role holds every business permission (`'*'`), and `permissions:sync` adds missing keys to it on every deploy. Both `companies.manage` and `branches.manage` have existed since the permissions PR (26 Nov 2026), so no Admin needs to add them. Manager and Accountant hold `companies.view` only.

## Consequences

- A business can run several GSTINs. Pages that choose a company (Trial balance, Financial years, Settings for) or a branch (Bills, Credit notes, Stock, Shifts) list the new ones automatically. `books:check` checks each company's trial balance.
- No migration. Three new routes, each behind `can:`.
- Revisit when archiving companies or branches is needed, or when a company's state must follow a changed GSTIN.

## Amendment, 24 December 2026: each company's own name and address (from #143's staging test)

### Context

QA Cutoff Co's bills and credit notes printed "Gwalior POS" above QA Cutoff Co's GSTIN and legal name. "Name shown on bills and screens" (`business.display_name`) could be set for the whole business, and a new company takes every setting from the whole business (decision 5). The new company's invoice also printed "No address set", because the Add company form asked for no address. CGST Rule 46(a) needs the supplier's address on a tax invoice, and Rule 53(1A)(a) needs it on a credit note.

### Decision

1. **The name on a document comes only from its own company.** `business.display_name` can now be set only for a company (`scopes: ['company']`). The name is the company's own value, or else the company's name, and never another company's. `ShopDetails` already reads it at the company and stores it on each document (`shop_name`), so documents keep the name they printed.
2. **The migration copies the old value.** `2027_01_17_100000_move_display_name_to_the_first_company` copies a business-wide value to the business's first company, unless that company already has its own. It runs per business inside `TenantContext::run()` and is audited as the system (`setting.changed`). Until #143 every business had one company, so its bills print what they printed. The business-wide row stays, and is never read again, so the previous release still reads the same name after a rollback.
3. **The address is asked for on the form, and is required with a GSTIN.** The form saves it as the company's `business.address` in the same transaction as the company, through `SettingsService`. The form shows every problem at once (`CompanyService::refusalsForNew`). A company without a GSTIN doesn't issue tax invoices (ADR 0035 §9), so its address may come later. The page warns on any company without an address and links to its business profile. No phone is asked for: Rule 46 doesn't need one, and there is no phone setting.
   - We chose this over refusing billing until an address is set. A counter's printed bill is never refused or held for the shop's setup (ADR 0039), so a block would hold back only the web counter, and a device would still print without the address. Asking when the company is added closes the gap where it opens.
4. After "Company added", the form starts again, with the books beginning on the first day of the current financial year.

### Consequences

- An existing company without an address (like QA Cutoff Co on staging) keeps printing "No address set" until an Admin adds it in its business profile. Its card on `/companies` says so.
- Every new setting that prints on a document is company or branch only, never business-wide.
