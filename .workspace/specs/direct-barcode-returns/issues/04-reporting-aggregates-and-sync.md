# 04: Reporting aggregates, profit impact and sync support

**What to build:** Ensure all return aggregates, shift/channel/product reports, and platform sync document builders handle unreferenced **Direct Barcode Return** («مرتجع بدون فاتورة») rows accurately without requiring an original order row.

**Blocked by:** 02: Core Direct Barcode Return flow in Direct Sale

**Status:** done

- [x] Return summary, profit-impact SQL, and item line queries include unreferenced return lines using `COALESCE` over line product/cost snapshots and `LEFT JOIN` on `order_items` and `orders`
- [x] Channel / order-type breakdowns attribute direct barcode returns to `instant_sale` (Direct Sale)
- [x] The Most Returned Products report includes items from unreferenced returns alongside invoice-linked returns
- [x] Platform sync order-return builder handles `order_id = null` cleanly and includes direct-return and unit-price fields additively
