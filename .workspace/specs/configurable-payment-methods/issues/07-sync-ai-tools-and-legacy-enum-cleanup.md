# 07: Platform Sync, MCP AI Tools & Legacy Enum Cleanup

**What to build:** Platform Sync payloads and MCP AI analytics/views handle arbitrary configured **payment method** `code` values dynamically, and the legacy hardcoded 3-case order payment enum is retired with zero remaining callers (while keeping misc shift **revenues** and **web orders** untouched per ADR 0004).

**Blocked by:** 02: Dynamic Payment Methods in POS Checkout, Credit Collection & External Bill Splitting, 03: Dynamic Payment Methods in Returns & Refunds, 05: Dynamic Shift Closing & Money Stats, 06: Dynamic Order Tables, Channel Mix, Admin Filters & Exports

**Status:** ready-for-agent

- [ ] Platform Sync builders for **orders**, **order returns**, and day summaries serialize each payment/refund/collection's `method` string `code` cleanly without relying on the hardcoded enum.
- [ ] MCP AI SQL views, analytics tools, and the AI glossary reflect configurable **payment methods** dynamically (supporting custom `code` values in sales breakdowns, shifts, orders, and returns analysis).
- [ ] The hardcoded 3-case order `PaymentMethod` PHP enum and TypeScript union are retired with no remaining references across `larament/`, while `RevenueMethod` and `WebOrders` (`WebPaymentModal` and `web_preferences.payment_method`) remain intentionally untouched per ADR 0004.
- [ ] Quality gate passes (`composer review` — Pint, Pest with zero new failures, PHPStan level 5 — plus frontend TypeScript/Vite build) and permanent docs (`docs/` and `CHANGELOG.md`) are updated for the shipped behaviour.
