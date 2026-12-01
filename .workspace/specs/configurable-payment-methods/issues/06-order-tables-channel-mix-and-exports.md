# 06: Dynamic Order Tables, Channel Mix, Admin Filters & Exports

**What to build:** Admin **order** resources, **shift**/**period** order tables, channel payment mix reports, credit collection tables, return tables, and order exporters display and filter by any configured **payment method** dynamically instead of three fixed columns/cases.

**Blocked by:** 01: Payment Methods Filament CRUD & Default Seeding, 02: Dynamic Payment Methods in POS Checkout, Credit Collection & External Bill Splitting, 03: Dynamic Payment Methods in Returns & Refunds, 05: Dynamic Shift Closing & Money Stats

**Status:** ready-for-agent

- [ ] **Shift** and period **order** tables, credit collection tables, return tables, and the admin **order** payment relation manager display readable Arabic labels for all configured **payment methods** (including archived methods on historical rows) and allow filtering by any configured method.
- [ ] The channel payment mix report and widget aggregate and display sales across every configured **payment method** with activity or active status, ordered by `sort_order`.
- [ ] Order CSV/Excel exporters include dynamic payment-method columns or method breakdowns covering custom and archived methods used in the exported scope.
- [ ] Automated tests cover filtering by a custom payment method, rendering archived method labels in admin tables, and exporting orders paid with custom methods.
