# 0005. Milestone 1 scope: features pulled forward, spikes deferred

- Status: Accepted
- Date: 2026-11-24
- Deciders: Nitin (product owner)
- Relates to: architecture.md §3, §14; build-brief.md §11

## Context

Architecture §14 defines Phase 0 as technical spikes (Tauri printing and web views, row-security load, Tally XML, GSP sandbox, payment shortlist), followed by Phase 1, the foundation. The brief's first milestone covers "doc Phase 0 and Phase 1". It adds items that §3 schedules later, and it forbids starting the counter, sync, e-invoicing, DMS and PWA in this milestone.

## Decision

1. **Pulled forward into milestone 1:**

   | Feature | Phase in §3 | What milestone 1 delivers | Why |
   | --- | --- | --- | --- |
   | ADM-04 Device management | 2 | Device registration, per-device tokens, remote revoke | Cashier PIN login needs a registered device |
   | ADM-05 Language | 2 | Hindi and English for every screen, per user | Cheaper than retrofitting every screen later |
   | ADM-06 Setup wizard | 3 | Skeleton only | The settings framework needs an entry point |
   | INV-08 Price lists | 3 | Price lists by customer group. Schemes (buy-x-get-y) stay in Phase 3 | Part of the masters in brief §11 |
   | INV-11 Variants | 7 | `item_variants` schema and basic maintenance. The size–colour matrix screen stays in Phase 7 | Avoids a breaking item-model change later |

   Also added: the typed settings framework (brief §4) and the Super Admin and Admin panel shells.

2. **Phase 0 in this milestone** covers what the foundation depends on: tool and package compatibility, PostgreSQL 10 behaviour, row-security cost, the deploy pipeline and host limits (validations V1–V6 and H1–H7 in the plan).

3. **Deferred spikes** run at the start of the phase that needs them: Tauri printing and web views (Phase 2), GSP sandbox round trip (Phase 5), Tally XML and Alteration ID (Phase 6). The payment provider shortlist is prepared before Phase 3.

## Consequences

- Milestone 1 is larger than architecture Phase 1. It is split into 14 small pull requests.
- Estimates for Phases 2, 5 and 6 are produced when their spikes finish, not all at once after Phase 0 as §14 describes.
- The risks in architecture §15 that these spikes address stay open until then.
