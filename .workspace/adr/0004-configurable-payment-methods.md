# Configurable payment methods referenced by immutable code

Status: accepted (2026-12-01)

Order payments, refunds, and external seller collections reference a configurable **payment method** (`PaymentMethod`) by an immutable string `code` (such as `cash`, `card`, `talabat_card`, or generated slugs for custom methods) instead of migrating `payments.method`, `refunds.method`, and `external_order_collections.method` to a foreign-key `payment_method_id` column. Only the built-in `cash` method affects physical drawer cash; all other methods are non-cash.

Two sibling flows intentionally stay hardcoded in this phase: misc shift **revenues** (`RevenueMethod`: `cash` / `card`) and **web orders** (`WebOrders` website API and cashier modal). Full configurable receipt layout is also deferred to a separate effort; for now a single boolean setting toggles payment method visibility on customer receipts.

## Considered Options

- **Foreign-key `payment_method_id` across all tables**: cleaner relational integrity, but requires backfilling historical rows, changing Platform Sync payload contracts, and updating AI SQL views and existing integrations at higher migration risk.
- **Unifying `RevenueMethod` and `WebOrders` immediately**: expands blast radius into website/Paymob contracts (`turbo_tenant`) and shift misc-revenue flows that do not yet need custom payment methods.

## Consequences

- Creating a payment method locks its `code` once saved; admins can freely edit the Arabic display label, sort order, active status, and **order type** restrictions without breaking historical records, Platform Sync, or AI query views.
- Used payment methods cannot be hard-deleted; they are archived/deactivated so historical orders, shift reports, and reprinted receipts continue to resolve their display labels.
- Future work unifying `RevenueMethod` or `WebOrders` can adopt the same `code`-keyed `PaymentMethod` catalog without schema changes to `payments` or `payment_methods`.
