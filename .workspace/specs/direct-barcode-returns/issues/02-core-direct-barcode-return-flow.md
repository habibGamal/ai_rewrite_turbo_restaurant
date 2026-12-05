# 02: Core Direct Barcode Return flow in Direct Sale

**What to build:** Deliver an end-to-end **Direct Barcode Return** («مرتجع بدون فاتورة») flow in Direct Sale that lets an authorized cashier scan item barcodes into a multi-item return basket without an original receipt reference, refund via a selectable payment method (defaulting to Cash), restock returned pieces, and update the current shift's drawer cash.

**Blocked by:** 01: Vendor Console toggle and order.direct_return permission

**Status:** done

- [x] Order return storage supports unreferenced returns (`order_id = null`, `order_type`, idempotent `client_uuid`) and product-level return lines with cost and price snapshots without breaking existing invoice-linked returns
- [x] In Direct Sale (`F10`), users with both `order.return` and `order.direct_return` see a mode switcher («مرتجع بفاتورة» / «مرتجع بدون فاتورة», defaulting to receipt mode); users with only `order.direct_return` open directly in barcode mode
- [x] Scanning active sellable products (primary, pack, and scale barcodes, plus quantity multipliers like `3*code`) adds or increments lines in the return basket; manual name search, exchanges, damaged/non-restock toggles, raw materials, and inactive products are excluded
- [x] Submitting is idempotent on `client_uuid`, records `tax_amount = 0`, always restocks pieces (expanding manufactured recipes) into the resolved terminal/product warehouse at current unit cost, deducts cash refunds from the current shift's expected drawer cash, and prints no receipt
