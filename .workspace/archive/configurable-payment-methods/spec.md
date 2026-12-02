# Configurable Payment Methods & Receipt Display

## Goal

Replace the fixed 3-option payment method list (`كاش`, `فيزا`, `فيزا طلبات`) with admin-configurable **payment methods** (`PaymentMethod`), including per-**order type** availability rules, and display recorded payment methods on customer receipts behind a visibility toggle.

## Decisions

- **Management & Lifecycle**: Admin/Manager users manage payment methods in a dedicated Filament Resource (`PaymentMethod`): create (with immutable `code` slug and Arabic `label`), edit label, reorder (`sort_order`), activate/archive, and delete only when there is zero historical usage.
- **Defaults & Protection**:
  - `cash` (`كاش`) and `card` (`فيزا`) are seeded for all business types, permanently active, and protected from deletion.
  - When business type is `restaurant` (or historical `talabat_card` rows exist), `talabat_card` (`فيزا طلبات`) is seeded by default without deletion/deactivation protection.
- **Cash Drawer Rule**: Only `cash` affects physical drawer cash (`availableCash`); all other methods are non-cash.
- **Order-Type Restrictions**: Many-to-many association between `PaymentMethod` and **order type** (`OrderTypeRow`). Empty selection means available for all order types; non-empty restricts POS checkout and credit collection to those order types.
- **Scope**:
  - Uses configurable `PaymentMethod`: order payments, credit collections, **order returns** / refunds (all active methods, ignoring order-type restrictions), and **external seller** collections (`cash` allocated first, then `sort_order`).
  - Intentionally unchanged (see ADR 0004): misc shift **revenues** (`RevenueMethod`) and **web orders** (`WebOrders` module & modal).
- **Customer Receipts**:
  - Boolean setting (enabled by default) toggles payment method display on customer receipts (kitchen tickets remain unchanged). Full receipt layout customization is deferred to a separate effort.
  - Customer receipts show each used payment method and its recorded net amount (combining restaurant payments and external seller collections on guest bills), keep `المدفوع` / `المتبقي` for partial payments, and show `غير مدفوع` when unpaid. Cash tendered/change is not persisted separately.
- **Reports, Shift Closing, Sync & AI**: Shift stats, order tables, channel reports, exports, and MCP AI tools report payment methods dynamically while keeping drawer cash strictly `cash`. Platform Sync sends each method's `code`.
