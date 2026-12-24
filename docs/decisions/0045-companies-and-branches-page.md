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
