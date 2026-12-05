# 03: Editable per-piece return price and price-override audit

**What to build:** Let the cashier modify each line's per-piece return price in the **Direct Barcode Return** («مرتجع بدون فاتورة») basket to any positive amount (below or above the item's current sell price) while keeping a full audit trail of the default sell price vs. final returned unit price.

**Blocked by:** 02: Core Direct Barcode Return flow in Direct Sale

**Status:** done

- [x] Each line in the barcode return basket defaults its per-piece return price to the product's current sell price and allows editing to any positive value (`> 0`), updating line and total refund amounts live
- [x] Re-scanning a barcode already in the basket increments its quantity while preserving the cashier's modified per-piece price
- [x] Backend validation rejects non-positive prices (`<= 0`) and persists both `default_unit_price` (current sell price at scan/return time) and `unit_price` (final per-piece return price) on every returned line
- [x] Price overrides are recorded in structured application logs alongside cashier, shift, and return identifiers
