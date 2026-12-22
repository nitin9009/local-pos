# 0035. A web counter, online only, in the back office

- Status: Accepted
- Date: 2026-12-22
- Deciders: Nitin (product owner)
- Relates to: architecture.md §8 (offline sync), §14 (Phase 2), TDR-6, NFR-1, NFR-2, NFR-6, NFR-8; ADRs 0017, 0019, 0022, 0023, 0024, 0025, 0026, 0030, 0031 (amendment of 22 Dec 2026), 0032

## Context

Phase 2 ships the Tauri counter, which bills offline (NFR-1). It can't start until the hardware for the C0 spike is here, and until then billing can't be tested at all. Most of the server work (sales invoices, posting, returns) is done before that.

A counter page in the existing Laravel and Inertia app can use that server work as soon as it exists. That page can't bill offline, so it doesn't replace the Tauri app. Its billing screen is the same one the Tauri app needs. Nitin asked for it on 22 Dec 2026, in the order and with the rules below.

## Decision

### 1. Scope

- **The web counter is a page at `/counter`** in the back office. It works only online.
- **The Tauri app stays the offline counter,** and NFR-1 is proved on it alone. Nothing in `docs/architecture.md` changes. This adds a second, online way to make the same bills.
- **Order:** W1 (the screen and the header button) and W2 (save, print, returns) come right after S3 and S4, and before A1. Billing can then be tested on staging while the hardware for C0 is arranged.

### 2. One billing screen, shared

- **The billing screen is built as shared components in `packages/ui`:** scan or search, quantity, packs, discounts within the role's limit, payment, and the receipt preview.
- **The TypeScript price and tax calculator runs from the shared fixtures** (`tests/Fixtures/price-rules.json`, and S1's tax fixtures), as the server's does.
- **A4 reuses these components in the Tauri app** instead of building its own.

### 3. Numbers come from the server

- **Each web counter is a registered counter** (a `counters` row, ADR 0022), with its own series per company and financial year, like a device counter's.
- **The server issues the number** with `DocumentNumbering::issue()`, inside the transaction that saves the bill. There are no device-issued numbers here; S2's `record()` is for device counters only.
- **A counter's series has one issuer.** A counter is either a web counter or has devices, never both, so two issuers can't collide. W1 settles how a counter is marked.

### 4. Saving

- **The bill goes in a POST to a sales endpoint.** It is saved and posted through S3 (S4 for returns and exchanges) in one transaction.
- **The browser makes the invoice's UUID** (UUIDv7, as every device makes its records' keys). It is the idempotency key:
  - a double-click or a retry with the same UUID returns the first invoice and its number;
  - the same UUID with different content is refused, as the Posting Service does.
- **If the network fails, nothing is saved.** The cart stays on screen, with a clear message in Hindi or English.
- **An unsaved bill is never printed.** The receipt is printed only from a saved invoice, after the server has answered with its number.
- **The same rules as every bill apply:**
  - a bill dated in a locked period posts on the first open day, reported late and flagged (ADR 0031);
  - a B2B bill is refused for a business that e-invoicing applies to (ADR 0026), until Phase 5;
  - payment modes and the amount-filled UPI QR are as the Phase 2 plan decides.

### 5. Printing

- **There are 80 mm and 58 mm receipt views.** They are sized with CSS `@page`, carry the Rule 46 particulars, and use the thermal receipt's layout. They print through the browser and the Windows printer driver.
- **A4 and A5 come from S8's PDF.**
- **The deploy runbook will document** Chrome's `--kiosk-printing` for silent printing, and the driver's option to open the cash drawer.
- **No QZ Tray or other print agent.** Nothing is installed on the shop's PC.
- **The receipt page has no inline script.** Printing starts from a bundled script, so the CSP stays as it is.

### 6. Who sees it, and the header button

- **A "POS counter" button sits in the header, just before the notification bell.** It shows only to users who hold `sales.bill` at a branch or counter (a role at the business or company counts for its branches). On narrow screens it shows only its icon, with a translated `aria-label`.
- **`/counter` opens in a full-screen layout without the sidebar.**
  - A branch and counter picker appears when the user may bill at more than one.
  - "Back to back office" shows to users who have other rights.
- **A user whose only right is billing (a Cashier) lands on `/counter` after sign-in.**
- **The route is behind `can:`,** checked at the branch or counter concerned. The picker lists only the user's own scopes.
- **Tests cover** who sees the button, and a 403 on `/counter` without the right.
- **Sign-in is the user's own account and password** (with two-factor where it applies, ADR 0017), not a PIN. PINs stay on registered devices (ADR 0023).
- **Support never bills.** W1 adds `sales.*` to the permissions that boot refuses in `support.write_permissions`.

### 7. Keyboard

- **One key map, in `packages/ui`, is shared with the Tauri app.** It avoids keys the browser keeps: Ctrl+W, Ctrl+T, Ctrl+N, F5 and F12.
- **A sale must work with keyboard and scanner only, in the browser:** the NFR-8 checks, with axe.

## Consequences

- **Easier.**
  - Billing, posting, returns and receipts are tested on staging before the hardware arrives.
  - The billing screen is built once.
  - A shop with steady internet can bill from any Windows PC with Chrome, without installing anything.
- **Harder.**
  - Two counter clients must stay in step. The shared components, the shared key map and the shared fixtures keep the difference to the shell around them.
  - Each save crosses to the US East host. NFR-2's 1-second limit is for the Tauri counter on the reference PC. The web counter aims for it but isn't held to it.
- **Not offline.** If the network goes, the web counter stops saving. A shop that must bill through outages uses the Tauri app.
- **Revisit** once the Tauri counter ships: whether the web counter stays as a backup, or for shops that never go offline.
