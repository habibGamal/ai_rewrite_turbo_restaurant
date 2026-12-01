# 03: Dynamic Payment Methods in Returns & Refunds

**What to build:** Cashiers and admins processing **order returns** (including instant returns and exchanges) can select from all active configured **payment methods** for refund payouts and exchange differences, and admin return views display the configured method labels.

**Blocked by:** 01: Payment Methods Filament CRUD & Default Seeding, 02: Dynamic Payment Methods in POS Checkout, Credit Collection & External Bill Splitting

**Status:** ready-for-agent

- [ ] The POS return/exchange modal offers all active configured **payment methods** for refund payouts (ignoring **order type** restrictions and excluding archived methods), while exchange payment collection respects the active methods for the exchange **order type**.
- [ ] Return and instant-return backend validation and services accept any active **payment method** `code` for refunds and persist `Refund` records without restricting to `cash`/`card` or the fixed 3-case enum.
- [ ] Admin **order return** detail views display each refund's configured **payment method** Arabic label cleanly, including archived methods on historical returns.
- [ ] Automated tests cover refunding with a custom payment method, rejecting archived/unknown refund methods, and preserving historical return labels after a method is archived or renamed.
