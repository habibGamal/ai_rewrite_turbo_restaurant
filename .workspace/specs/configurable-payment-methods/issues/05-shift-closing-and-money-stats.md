# 05: Dynamic Shift Closing & Money Stats

**What to build:** Shift closing, **terminal** cash drawer reconciliation, and shift/period money summary widgets aggregate and display totals dynamically for all configured **payment methods** (plus any archived methods with activity in that **shift** or period), while keeping drawer cash strictly tied to `cash`.

**Blocked by:** 01: Payment Methods Filament CRUD & Default Seeding, 02: Dynamic Payment Methods in POS Checkout, Credit Collection & External Bill Splitting, 03: Dynamic Payment Methods in Returns & Refunds

**Status:** ready-for-agent

- [ ] **Shift** closing and **terminal** session drawer breakdown count only `code = 'cash'` payments, cash external collections, cash **revenues**, minus cash refunds, settlements, and expenses toward physical drawer `availableCash` / `end_cash`.
- [ ] **Shift** and period money summary services and stats widgets render per-method totals dynamically for every active **payment method** plus any archived method that has payments or refunds in the selected **shift** or date range.
- [ ] Return summary statistics dynamically aggregate refunds across all active or historically used **payment methods** rather than only three hardcoded buckets.
- [ ] Clicking a payment-method stat card filters the corresponding **shift** or period orders table by that method `code`.
- [ ] Automated tests verify shift closing drawer math with custom non-cash methods (ensuring they never inflate `availableCash`) and dynamic stats rendering for active and archived methods.
