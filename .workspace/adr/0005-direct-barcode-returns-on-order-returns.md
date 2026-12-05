# Extend order_returns for direct barcode returns without an original order

Status: accepted (2026-12-05)

Direct barcode returns (`direct_return` / «مرتجع بدون فاتورة») in Direct Sale are stored in the existing `order_returns`, `order_return_items`, and `refunds` tables rather than introducing separate `direct_returns` tables. `order_returns.order_id` becomes nullable (and carries `order_type` plus an idempotency `client_uuid`), while `order_return_items` gains nullable `product_id`, `default_unit_price` (sell price snapshot when scanned), `unit_price` (final per-piece refund price), and `unit_cost` (restock cost snapshot).

## Considered Options

- **Separate `direct_returns` / `direct_return_items` tables**: avoids altering `order_returns.order_id` nullability, but forces every shift cashbox formula, return report (`ReturnsAggregates`), admin list/view screen (`OrderReturnResource`, `ReturnsReport`), and Platform Sync builder to union or duplicate queries across two schemas.
- **Synthetic placeholder `Order` row**: avoids nullable foreign keys, but pollutes order counts, sales totals, order numbering, and channel metrics with fake zero/negative orders.

## Consequences

- Shift expected drawer cash (`ShiftsReportService`), `ReturnsAggregates`, `ChannelPerformanceReportService`, `OrderReturnResource`, `ReturnsReport`, and `OrderReturnBuilder` automatically include direct barcode returns in one unified ledger.
- Report queries and UI formatters that join `order_items` or `orders` must use `LEFT JOIN` and null-safe fallbacks (`COALESCE(ori.product_id, roi.product_id)`, `COALESCE(ori.unit_cost, roi.cost, 0)`, `COALESCE(ro.type, orr.order_type, 'instant_sale')`), and display «مرتجع بدون فاتورة» whenever `order_id` is `null`.
- Unreferenced returns record `tax_amount = 0`, do not dispatch the order-linked `OrderReturned` event, and log `default_unit_price` vs. `unit_price` for price-override auditing.
