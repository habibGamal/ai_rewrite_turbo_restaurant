# 04: Customer Receipt Payment Methods Breakdown & Visibility Toggle

**What to build:** Customer receipts (both single-page and multi-page footer formats) display the **payment method**(s) and recorded net amounts used on the **order**, controlled by an admin toggle setting, while kitchen tickets remain unchanged.

**Blocked by:** 01: Payment Methods Filament CRUD & Default Seeding, 02: Dynamic Payment Methods in POS Checkout, Credit Collection & External Bill Splitting

**Status:** ready-for-agent

- [ ] A boolean **setting** (`إظهار طرق الدفع في الفاتورة`, enabled by default) appears in Filament Settings and controls whether payment method details render on customer receipts.
- [ ] When enabled, customer receipts display each **payment method**'s preserved Arabic label and recorded net amount paid on the **order** (supporting single and split multi-method payments).
- [ ] For guest bills containing **external seller** items, the receipt combines restaurant payments and external collections per **payment method** so the customer sees the full amount paid per method.
- [ ] Unpaid (`pending`) **orders** display `غير مدفوع` when the toggle is enabled; partially paid **orders** continue to display `المدفوع` and `المتبقي` alongside the paid method breakdown; historical reprints still resolve labels for archived methods.
- [ ] Kitchen tickets (initial and change tickets) remain unchanged and never print payment method details; disabling the toggle omits payment method rows from customer receipts while keeping partial `المدفوع` / `المتبقي` behaviour intact.
