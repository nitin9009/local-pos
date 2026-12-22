# Runbook: choosing the pilot business

The Phase 3 pilot runs the counter at a real retailer for a month. A business may be the pilot only if every point below holds. Check them with the owner and their CA before anything is installed.

## 1. Criteria

1. **Its AATO is under ₹5 crore.** Aggregate annual turnover, across every GSTIN on its PAN, must not have gone above ₹5 crore in any financial year from 2017–18. Above that, a B2B invoice needs an IRN from the e-invoicing portal, and e-invoicing arrives only in Phase 5.
   - Enter its turnover declarations in the app (ADR 0026) before the pilot starts, so the applicability check works from real figures.
   - For a business that e-invoicing applies to, the counter refuses B2B bills with a clear message (Phase 2 plan, S1). B2C bills aren't affected.
2. **Its data goes only to the production host in India.** The interim US host takes only test or anonymised data (ADR 0001). The production region and PostgreSQL must be chosen and live first.
3. **Your CA has answered the open questions** in the Phase 1 close-out report: books per GSTIN, stock and the cost of sales, the valuation method, late credit notes and retention.
4. **No cess goods** (tobacco, aerated drinks). The tax masters don't carry cess yet.
5. **Say whether it is a composition dealer.** That decides whether its counter prints bills of supply, and how much of that path is tested first.
6. **Its counter PCs and printers are supported:** the lowest supported PC fixed by C0, and printers from the tested list.
7. **The installer is signed** with the Windows code-signing certificate, so SmartScreen doesn't warn.

## 2. Record

Write the business's name, the date and who checked each point in the pilot's QA record, before installing.
