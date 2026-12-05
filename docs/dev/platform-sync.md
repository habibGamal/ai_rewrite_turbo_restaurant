# Platform sync

Each install can be **paired** with the central sync/reporting platform, which collects documents from all shops for owner dashboards. This is a different system from the ordering website.

## Pairing

Admin page «ربط المنصة» (`PlatformConnectionPage`): enter «رابط المنصة» and the «كود الربط» issued by the platform, then «ربط». The POS calls `POST {platform}/api/v1/pair` and stores the returned token in `platform_connections`. «فك الربط» unpairs.

## Outbox

- `App\Sync\SyncOutboxObserver` and explicit `Outbox::record(DocumentType, uuid)` calls write outbox rows inside the business transaction.
- `platform:sync` (every minute) builds batches with `BuilderRegistry`, gzips them and posts them to `{platform}/api/v1/ingest/batches` with `Authorization: Bearer <token>`, `Idempotency-Key: <batch uuid>`, `X-Schema-Version: 1` and `X-Pos-Version`.
- `platform:heartbeat` reports health every five minutes; `platform:prune` deletes sent rows older than 30 days.
- The page offers «مزامنة الآن», «إعادة محاولة الفاشل» and «إعادة إرسال فترة». «إعادة محاولة الفاشل» (`SyncOutbox::retryFailed()`) clears `failed_at`, `attempts`, `next_attempt_at` and `batch_id`: a row that failed with its whole batch keeps its `batch_id`, and the sender never picks up a row whose batch is no longer pending.

## Document types

`App\Sync\DocumentType`: `order`, `order_return`, `shift`, `expense`, `revenue`, `revenue_type`, `purchase_invoice`, `purchase_return`, `waste`, `stocktaking`, `inventory_day`, `day_summary`, `product_group`, `product`, `recipe`, `category`, `supplier`, `expense_type`, `staff`, `audit_log`.

The day summary carries totals including `refunds_total`, `refunds_cash`, `fees_total`, `equipment_total`, `revenues_total`, `guests_total`. When a closed shift's money is edited, its day summary is queued again. Order payments, external seller collections, and order return refunds serialize each configurable payment method's immutable string `code`.

### Drawer sessions in sync payload

To support multiple terminals without breaking older platform versions, drawer data is added additively:
- **Shift payload**: includes `terminal_sessions` list with `uuid`, `terminal_name`, `is_default`, cashier info, closing user, `opening_cash`, `expected_cash`, open/close timestamps, `close_note`, and nested `handovers` (`from`, `to`, `note`, `at`).
- **Shift re-sync triggers**: opening a drawer, closing a drawer, or executing a cashier handover automatically queues a re-sync of the parent shift document.
- **Related documents**: `expense`, `revenue`, and `order_return` documents carry `terminal_session_uuid`; `order` documents carry `terminal_name` and per-line `tax_rate` and `tax_amount` (`Payload::money`) on each `items[]` entry.

::: warning Adding a field
The receiving platform is not in this repository. A new document type or payload field also needs matching handling there.
:::

## Runbooks

Operational recovery procedures (such as historical shift date recovery with `platform:repair-shift-dates`) live in [Operations runbooks](/dev/ops/runbooks#historical-shift-date-recovery).
