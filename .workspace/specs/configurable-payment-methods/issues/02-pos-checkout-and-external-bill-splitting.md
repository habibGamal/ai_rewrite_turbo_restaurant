# 02: Dynamic Payment Methods in POS Checkout, Credit Collection & External Bill Splitting

**What to build:** Cashiers completing **orders**, instant sales, deferred credit collections, and guest bills with **external seller** items can pay using any active configured **payment method** permitted for that **order**'s **order type**, with full backend validation and persistence.

**Blocked by:** 01: Payment Methods Filament CRUD & Default Seeding

**Status:** ready-for-agent

- [ ] POS checkout modals (order completion, credit collection, and instant sale) and the customer display render active **payment methods** filtered by the **order**'s **order type** in configured `sort_order`, supporting both single-method and split multi-method payments.
- [ ] Backend tender validation and order payment services accept any active **payment method** allowed for the **order**'s **order type** and reject unknown, inactive, or order-type-disallowed payment methods with clear Arabic validation messages.
- [ ] Switching an **order**'s **order type** before checkout updates the selectable payment methods in the POS UI to match the new **order type**.
- [ ] When splitting a guest bill that includes **external seller** items, external collections are allocated across the tendered payment methods with `cash` prioritized first followed by configured `sort_order`, recording each collection with the method `code`.
- [ ] Order history entries and payment persistence store the payment method `code` without relying on the fixed 3-case enum list, and only `cash` contributes to drawer cash calculations.
