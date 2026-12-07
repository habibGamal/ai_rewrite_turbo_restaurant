# Money: charges, returns, shifts

This page explains how every money feature reaches the shift's **expected cash** and the reports.

## Shift cash formula

The expected drawer cash («النقدية المتاحة») is computed by `ShiftsReportService::calculateShiftStats()['availableCash']`:

```
opening cash
+ cash payments received in this shift
+ cash revenues
+ external cash
− external seller settlements
− expenses
− cash refunds paid in this shift
```

Payments count in the shift that **received** them, so a pay-later order adds only what was paid, and a later collection adds to the collecting shift.

Order payments, refunds, and external seller collections reference configurable `PaymentMethod` records by immutable string `code` (see ADR 0004). Only `code = 'cash'` affects `availableCash` (and `TerminalSessionService::breakdown()`), while `ShiftsReportService` (`paymentMethods`) and `ReturnsAggregates` (`refundMethods`) aggregate all active and historically used methods dynamically via `PaymentMethodCatalog`. Misc shift `revenues` (`App\Enums\RevenueMethod`) and `WebOrders` checkout intentionally stay on their dedicated flows.

At shift end (`ShiftService::endShift`):

- `end_cash` = expected cash, `real_cash` = counted cash.
- `losses_amount = end_cash − real_cash` (positive = shortage), `has_deficit` when positive.
- Ending is refused while orders are still in progress (web orders may carry over when `allow_web_orders_shift_transfer` is on).
- Held instant-sale carts are deleted.

## Custom fees

Free-text name + amount on any order type except instant sale (`OptionalFeature::CUSTOM_FEES`).

- Table `order_fees` (`name`, `name_key` for grouping, `amount`, `user_id`).
- `OrderFeeService::add / remove / suggestions` (most-used names first). Removing is audited.
- Updates `orders.fees_total`, recalculates totals, dispatches `OrderChargesChanged::FEES`.
- Permissions: `order.add_fees` (cashier), `order.remove_fees` (admin), `view_custom_fees_report`.

## Equipment

Flat price per use plus a cost (`OptionalFeature::EQUIPMENT`). Typical use: shisha, PlayStation, a rented tool.

- Tables `equipment`, `equipment_order_type` (which order types may use it), `order_equipment` (snapshot of name, unit price and cost per order line).
- `OrderEquipmentService::sync(orderId, [equipment_id => qty])`, `removeLine()`, `allowedFor($order)`.
- Lowering or removing needs `order.remove_equipment` and is audited.
- `equipment_total` adds to the order total; `equipment_cost` lowers its profit.

## Tax rules

Custom tax rules (`OptionalFeature::TAX_RULES`, `feature_tax_rules_enabled`) add category- and order-type-specific percentages on top of menu prices.

- **Tables and model:** `tax_rules` (`uuid`, `name`, `rate`, `all_categories`, `is_active`, `softDeletes`), `tax_rule_category`, and `tax_rule_order_type` (`App\Models\TaxRule`). `order_items` stores `tax_rate`, `tax_amount`, and `tax_rule_id` for each line.
- **Resolution (`App\Services\Tax\TaxRuleResolver`):** `rateFor($categoryId, $orderTypeCode)` loads active rules and the category parent map once per request and clears its memo when a `TaxRule` or `Category` changes. Matching logic lives in the shared pure method `matchCategory()`, used by both `rateFor()` and `previewRates()` (live unsaved-state preview on the admin page), while `normalizeRule()` normalizes both `TaxRule` models and unsaved form arrays across `loadActiveRules()`, `previewRates()`, and `conflicts()`. A line matches when the order type is attached to the rule and either an ancestor category or «كل الفئات» matches. The closest category wins (`own category > parent > grandparent > all_categories`); `0%` acts as an exemption; inactive rules and `WebOrders` types are ignored. `conflicts()` checks unsaved rule sets for duplicate `(category, order_type)` or duplicate `all_categories` pairs among active rules.
- **Admin editor (`App\Filament\Pages\TaxRules`, `/admin/tax-rules`):** Listed in `ModuleScreens::featureMap()` under `OptionalFeature::TAX_RULES` (`404` and hidden when off) and gated by `manage_tax_rules`. Single-form `Repeater` editing all non-deleted rules (excluding `WebOrders` types from the picker while preserving links to deactivated or disabled-module order types across saves), validating `TaxRuleResolver::conflicts()` before saving in one transaction (create/update/soft-delete + pivot sync), recording per-rule `AuditLogger` rows (`context = 'tax_rule'`), calling `TaxRuleResolver::clearMemo()` after pivot sync, and rendering a live read-only category × order-type preview table via `previewRates()` (`0%` for matched exemptions, `—` for no match).
- **Calculation (`OrderCalculationService`):** Applies only to order behaviours where `recalculatesTotals()` is true. Each line's tax base is `price × quantity − item_discount − order_discount_share` (where an order-level fixed or percent discount is split across lines by post-item-discount net value). Line tax is `round(tax_base × rate / 100, 2)`, and `orders.tax` is the sum of line taxes. Service charges, delivery fees, custom fees, and equipment are not taxed. `calculateProfit` subtracts `orders.tax` alongside item and equipment costs. Web orders preserve the website's stored `orders.tax` untouched.
- **Returns (`ReturnRefundCalculator`, `OrderReturnService`, `ReturnsAggregates`):** `ReturnRefundCalculator::lines()` uses each line's stored `tax_amount` (falling back to splitting `orders.tax` by gross line value when all items have `tax_amount = 0` and `orders.tax > 0`). Return item lines store their proportional `tax_amount` on `order_return_items` (rounded to `0.01`, final units absorb remainder, capped at `refund_amount`; fee and equipment lines store `0`), and `ReturnsAggregates::profitImpactSql()` (plus `CustomersPerformanceReportService`) excludes `order_return_items.tax_amount` from profit impact (`refund − tax − restocked cost`).
- **Cashier & instant sale (`OrderController`, `resources/js/utils/orderCalculations.ts`):** `OrderController::manage()` and `OrderController::instantPayload()` pass `taxRates` (`TaxRuleResolver::ratesForOrderType()`, `{}` when off) and `category_id` on products and order items; changing an order's type reloads `taxRates` for the new type. `calculateLineTaxes()` and `calculateOrderTotals()` mirror `OrderCalculationService::calculateAndApplyItemTaxes()` (with PHP-compatible half-away-from-zero `round2()`), pinned by `larament/tests/fixtures/tax-calculation-cases.json` (`TaxCalculationParityTest.php`). The «الضريبة» row in `ManageOrder`, `PaymentModal`, and `InstantSaleTab` is shown only when `features.tax_rules` is on and `tax > 0` (`ManageWebOrder` keeps showing website tax unchanged).
- **Receipts (`App\Orders\ReceiptView`):** `ReceiptView::forOrder()` builds `tax_lines` (`list<array{label, amount}>`), grouping items with `tax_amount > 0` by `tax_rate` into «ضريبة X%» rows (trailing zeros stripped, e.g. `14%`, `12.5%`), omitting `0%` lines, falling back to a single «الضريبة» row when `orders.tax > 0` without per-line `tax_amount` (web orders), and returning `[]` when `orders.tax` is `0` (so open orders lose their tax lines once recomputed while completed orders retain their stored lines). Consumed by `receipt-template.blade.php`, `receipt-footer.blade.php`, `ReceiptTemplate.tsx`, and `PartialReceiptTemplate.tsx` (`PartType.Footer`).
- **Feature off:** `TaxRuleResolver` returns `0%`. Open orders recompute to `0` tax on their next calculation (and their receipt tax lines disappear once recomputed), and cashier tax rows are hidden, while completed orders retain their stored `orders.tax` and receipt `tax_lines`. Permissions: `manage_tax_rules`, `view_tax_report`.
- **Reports, sync, and MCP:**
  - `App\Filament\Pages\Reports\TaxReport` («تقرير الضرائب», `ModuleScreens::featureMap()` => `OptionalFeature::TAX_RULES`, gated on `view_tax_report`) uses `TaxReportService` to report taxable net sales (derived in SQL from `price × quantity − item_discount − order_discount_share`), tax collected, refunded tax (by return date/shift from `order_return_items.tax_amount`), and net tax across completed orders, grouped by rate (with header-only website tax in «ضريبة طلبات الموقع»), rule (`TaxRule::withTrashed()`, fallback «ضريبة X%», plus «ضريبة طلبات الموقع»), category (full ancestor path from a single categories load, plus «ضريبة طلبات الموقع (غير موزعة على الفئات)»), and order type, with terminal tab scoping (`ReportTerminalScope`) and multi-sheet Excel export (`TaxReportExport`).
  - `ProductsSalesPerformanceReport` (`ProductsSalesReportService`, `ProductsSalesTableWidget`, `ProductsSalesTableExporter`) adds a `total_tax` («الضريبة») column and `ReturnsReport` (`ReturnLinesTable`, `ReturnedProductsTable`) adds a `tax_amount` («الضريبة المستردة») column, each visible only when `OptionalFeature::TAX_RULES` is enabled.
  - `ExpensesRevenuesReportService` excludes net collected tax (`orders.tax − taxRefunds`) from the `view_profit`-gated `total_revenues` and `net` figures. Because website orders already carried stored tax, `ExpensesRevenuesReportService` now leaves that net tax out of «إجمالي الإيرادات» and «الصافي», which changes those figures for existing website orders that carried tax.
  - `App\Sync\Builders\OrderBuilder` emits `tax_rate` and `tax_amount` (`Payload::money`) on each order item line.
  - `App\Mcp\Support\AiViews` exposes `tax_rate` and `tax_amount` on `ai_order_items` (refreshed by migration via `AiViews::installAvailable()`), with column notes in `DescribeDataModelTool` and a `tax` entry in `resources/ai/glossary.md`.

**Worked example:** A takeaway order has 2 pastries (`100 ج.م` each, `14%` rule) and 1 bottle of water (`50 ج.م`, `0%` exemption), with a `25 ج.م` fixed order discount:

1. Post-item-discount net values are `200 ج.م` (pastries) and `50 ج.م` (water), total `250 ج.م`.
2. The `25 ج.م` order discount splits `20 ج.م` (`200 / 250`) to pastries and `5 ج.م` (`50 / 250`) to water, giving tax bases of `180 ج.م` and `45 ج.م`.
3. Line taxes are `round(180 × 14 / 100, 2) = 25.20 ج.م` and `round(45 × 0 / 100, 2) = 0.00 ج.م`, so `orders.tax = 25.20 ج.م`.
4. `orders.total = ceil(250 + 25.20 − 25) = 251 ج.م`. If costs are `90 ج.م`, `orders.profit = 251 − 25.20 − 90 = 135.80 ج.م`.

## Guest count

`order_types.guests_mode`: `off`, `optional` or `required` (`App\Enums\GuestsMode`). Never asked on instant or web types.

- Asked when the order opens; editable from the order screen.
- Required mode blocks payment until a count is entered.
- Reports use `App\Core\Orders\GuestStats` (only orders with a count): guests, sales of those orders, average per guest.

## Returns

`OrderReturnService` handles returns, supported by `ReturnRefundCalculator`. Behind `OptionalFeature::RETURNS` (off on a fresh install). Returns happen **only from the POS**: the admin create page and `ReturnOrderAction` were removed, and «مرتجعات الطلبات» is a read-only list.

- **Proportional refund calculation**: a refunded line receives what the customer actually paid for it. An item discount stays on its line; order-level discounts are apportioned proportionally across lines based on post-item-discount value; dine-in service charge and taxes are refunded by proportional share; flat delivery fees are excluded; total rounding is shared. Partial quantities round to 0.01 with the final unit absorbing remainder.
- `OrderReturnService` caps line refunds at this calculated maximum and populates it automatically. The POS return screen displays the full calculation breakdown.
- Receipts print `#<order id>` as a Code128 barcode. Scanning it finds the order; bare digits search the current shift then older shifts (within `returns_max_days`).
- Each line has **restocked**: `true` returns the quantity to stock, `false` records it as damaged with no stock move.
- Only a **completed, fully paid** order can be returned (the order row is locked first), so a deferred order can't refund cash never collected. An order with returns can't be cancelled.
- Fee and equipment lines can be refunded too by `OrderReturnService` (`order_fee_id` / `order_equipment_id` on `order_return_items`).
- An exchange is a return plus a new instant sale in the same transaction; the refund is first applied as a credit tender. A card exchange sends the exact difference; split tenders above the total give the extra back from cash; totals compare at 2 decimals. The exchange order's receipt is printed.
- Refunds count in the shift that **paid** them (shift reports) or on the refund date (date reports). Current and period shift reports feature a dedicated returns table.
- Permissions: `order.return`, `order.direct_return`, `order.return_without_restock`, `order.return_any_age`, `view_returns_report`.
- Report helpers: `App\Services\Reports\ReturnsAggregates` (return item lines store `order_return_items.tax_amount`, and `profitImpactSql()` excludes it from profit impact).

### Direct barcode returns («مرتجع بدون فاتورة»)

`App\Services\Orders\Instant\DirectReturnService` (endpoint `POST /pos/direct-returns`, `InstantReturnController::storeDirect`) processes unreferenced barcode returns from Direct Sale (`InstantSaleTab` → `ReturnsModal` barcode mode):

- **Gating**: requires `OptionalFeature::DIRECT_ITEM_RETURNS` (`feature_direct_item_returns_enabled`, which strictly requires `OptionalFeature::RETURNS` as its parent in `FeatureService`) and the `order.direct_return` permission (off for the default `cashier` role).
- **Schema (`order_returns`, `order_return_items`)**: `order_returns.order_id` is nullable (`null` = direct return), with `order_type` (defaults to `instant_sale`) and unique `client_uuid` for idempotency. `order_return_items` adds nullable `product_id`, `default_unit_price` (sell price snapshot when scanned), `unit_price` (final per-piece refund price, any positive value), and `unit_cost` (restock cost snapshot).
- **Stock & tax**: always restocks active `Consumable` / `Manufactured` items (`RawMaterial` and inactive products are rejected) via `OrderStockConversionService::restockDirectReturnItems()` into `StockWarehouseResolver::forTerminal()`, records `tax_amount = 0`, does not print a receipt, does not dispatch `OrderReturned`, and logs price modifications (`default_unit_price` vs. `unit_price`).
- **Reports & sync**: `ReturnsAggregates` uses `LEFT JOIN`s and `isItemLineSql()`, `productIdSql()`, `orderTypeSql()` (defaulting to `instant_sale`), and `COALESCE(ori.unit_cost, roi.cost, 0)` so shift cash, channel performance, product returns, and `OrderReturnBuilder` sync payloads include direct returns seamlessly. Admin screens (`OrderReturnResource`, `ReturnedItemsRelationManager`, `ReturnLinesTable`, `ShiftReturnsTable`) badge unreferenced returns as «مرتجع بدون فاتورة» and surface edited unit prices.

## Multiple terminals & drawer sessions

When `OptionalFeature::MULTI_TERMINAL` is enabled, shifts contain independent drawer sessions (`terminal_sessions` table):

- **Architecture**: A shift starts when the first drawer opens. Subsequent drawers register under the same open shift with their own opening cash. One cashier operates one drawer session at a time.
- **Handovers**: A newcomer can take over an open drawer session without closing the shift; `terminal_session_handovers` records `from_user_id`, `to_user_id`, `notes`, and timestamps.
- **Financial breakdown**: `TerminalSessionService::breakdown()` computes cash by kind per drawer (opening cash, cash sales, cash revenues/in, expenses/out, expected cash).
- **Scoping**: Payments, expenses, revenues, returns, external collections, and seller settlements are stamped with `terminal_session_id`. Orders are stamped with `terminal_id`.
- **Closure**: A cashier closes their own drawer (`terminal.close`) recording expected cash. Managers can close another's drawer (`terminal.close_others`) with a mandatory reason. The shift ends once all drawers are closed.

### Sales point separation («فصل منافذ البيع»)

`OptionalFeature::TERMINAL_SEPARATION` (`feature_terminal_separation_enabled`), vendor only, effective only while multiple terminals are on (`FeatureService::terminalSeparationEnabled()`). **Separated sales points behave like separate branches of the same brand on one system.**

- **Stock**: `terminals.warehouse_id` is the sales point's issue warehouse. `App\Services\StockWarehouseResolver` picks the warehouse of every sold line: separated → `Terminal::issueWarehouseId()` of `orders.terminal_id` (stopped or missing warehouse → default warehouse); not separated, or an order with no terminal → `Product::stockWarehouseId()` (product → main category → default). Manufactured components follow the sold item; returns go back to the original sale movement's warehouse, so changing the mode never moves old stock. POS variant stock uses `forCurrentDevice()`.
- **Order ownership**: `TerminalSeparation::canAct()` allows an order only from the device bound to `orders.terminal_id` (no bound device, e.g. the admin panel, is never limited). `EnsureOrderTabAccess` (`order.tab`, on every POS route bound to `{order}`, web orders, delivery, external sellers and print) answers 403 with the owning sales point's name; the desk (`OrderController::index`) hides other sales points' orders and receivables; quick returns refuse them in lookup and store.
- **Web orders**: `SettingKey::WEB_ORDERS_TERMINAL_ID` (vendor console, empty = default terminal). `TerminalSeparation::assignWebOrder()` stamps it on the new web order and points the resolver at that terminal's open session of the shift, so web payments land in its drawer.

## Shift split and order move (vendor)

Vendor-only page `App\Filament\Pages\ShiftTransferTools` (`/admin/shift-transfer`, ability `vendor.shift_transfer`, same gate as the history import) over one engine, `App\Services\ShiftTransfer\ShiftTransferService`. Both operations work on **closed** shifts only, need a written reason, run in one transaction with the shifts locked, and are logged in `shift_transfers` (`kind` `split` | `move_orders`, a JSON `snapshot` of every changed value, `undone_at`).

- **Split** (`split(Shift, cut, reason, ?cashier)`): a new shift (`start_at` = cut, `end_at` = the old end, `business_date` = the cut's date, cashier of the first order after the cut) takes every row of `orders`, `payments`, `expenses`, `revenues`, `order_returns`, `external_order_collections`, `external_seller_settlements` and `audit_logs` whose own `created_at` is at or after the cut (bulk updates, no model events), except `payments`: a payment of an order of the split shift goes with its order (moves iff the order's `created_at` is at or after the cut, whatever the payment's own time; it keeps its `terminal_session_id` when it stays, else is mapped to the twin), while a payment collecting an order of another shift keeps the time rule (`splitPaymentRows()`, decided before the orders move). Returns, expenses, revenues and external rows still follow their own time. Order numbers do not change. A drawer session that opened after the cut moves whole (with its handovers); one that crosses the cut is closed at the cut (expected cash recomputed) and gets a twin in the new shift on the same terminal, opening with that expected cash and taking the later handovers; moved money rows are remapped to the twin. `suggestCut()` is the middle of the longest gap between two orders.
- **Cash**: the old shift ends at the cut with `end_cash` = `ShiftsReportService::calculateShiftStats()['availableCash']` (inside `ReportTerminalScope::unscoped()`, as `ShiftService::endShift`), `real_cash` = `end_cash`, no loss. The new shift's `start_cash` = the old `end_cash` (+ the opening cash of drawers that moved whole, which left the old shift's `start_cash`); it keeps the original `real_cash` and gets `end_cash`, `losses_amount` and `has_deficit` recomputed. Sales, payments by method, expenses, revenues and refunds of the two shifts add up to the original shift (pinned in `tests/Feature/ShiftTransfer`).
- **Move orders** (`moveOrders(source, target, orderIds, reason)`): only `completed` / `cancelled` orders. Each order takes the rows recorded **in the source shift** that belong to it (payments, returns, external collections, audit rows of the order), whatever their time; payments taken in a third shift stay there (cash belongs to the shift that received it). Money rows go to the target's drawer session on the same terminal (else its first session). An `order_number` already used in the target gets the next free number (the old one is kept in the snapshot). `end_cash`, `losses_amount`, `has_deficit` and the affected sessions' `expected_cash` are recomputed; `real_cash` is untouched.
- **Preview** (`previewSplit`, `previewMove`) runs the same code inside a transaction that is rolled back, so it cannot differ from the execution. Warnings cover orders opened before the cut and paid after it (informational: the payment stays with the order), later returns, number conflicts and payments left in other shifts.
- **Undo** (`undo(ShiftTransfer, User)`) restores everything from the snapshot and deletes the shift and sessions a split created. It is refused when a shift's `money_edited_at` or `updated_at` is after the operation, a row was created in either shift afterwards, or a later non-undone transfer touches either shift (undo the newest first).
- **Audit**: one `AuditLogger` row per affected shift with context `shift_split` or `shift_order_move` (old and new cash figures, the reason).
- **Sync**: bulk updates bypass `SyncOutboxObserver`, so `queueSync()` queues the `shift` docs, `order` docs of moved orders and of orders whose payment, return or collection moved, `order_return`, `expense`, `revenue` and `audit_log` docs, and `day_summary` for every touched business date (and a `shift` `delete` for the shift an undo removes). No platform change is needed; the platform recomputes both the old and the new date when a document changes date.
- **Stock day** (`StockDayTransfer` + `StockDayRebuilder`, same transaction, ledger and undo; live `inventory_items` quantities are never written). *Split*, when the cut's date `D2` is after the source's `D1`: skipped with the warning «يوجد يوم مخزون بالتاريخ نفسه…» if any daily row exists in `(D1, D2]` (or none exists for `D1`); otherwise every `inventory_item_movements` row of `D1` created at or after the cut (all reasons) and every `D1` document created after it (`purchase_invoices`, `return_purchase_invoices`, `wastes`, `stock_issues`, `stock_transfers`, `stocktakings`, `manufacturing_orders`) get `business_date = D2`; a `D2` daily row is created for each `D1` pair (and pair with `D2` movements) with `D1`'s `closed_at` (a `D1` still open is closed at the cut, `D2` stays open and its rows are stamped `created_at` = cut so the day close aggregates from there); then `D1..D2` are rebuilt. *Move*, when source and target `business_date` differ: movements referencing the moved orders (`Order` morph) and their `OrderReturn`s get the target date and every day from the earliest to the latest date involved is rebuilt for the affected pairs; skipped with a warning if a pair lacks a daily row on a date it touches.
- **Rebuild rule**: the quantity columns use `InventoryDailyAggregationService::COLUMN_REASONS` (the day close's own reason mapping, extracted from `bulkAggregateWithInsertSelect`); the first day of the range keeps its `start_quantity`, later days open with the previous day's end; `end = start + net of all movements (in − out, any reason) + residual`, where the residual is the day's stored end minus start minus net, read before anything moved (the day close stores the live quantity, so it preserves any pre-existing drift and makes the last day end where it ended; open days have none). Changed daily rows and re-dated rows are in the snapshot (`rows`), created daily rows in `created_rows`; undo restores and deletes them and is refused if a touched daily row changed since or a movement was recorded on a created day.
- **Stock sync**: `inventory_day` for every date in `stock_dates` (a date left without rows after undo builds `null`, which `BatchSender` sends as a delete), plus `purchase_invoice` / `purchase_return` / `waste` / `stocktaking` for closed re-dated documents.

## Revenues and expenses

- Revenues (`OptionalFeature::REVENUES`): `revenue_types` and `revenues` (`amount`, `method` cash|card, `notes`, per shift). Admin only; the cashier never sees them.
- Expenses: the cashier adds shift expenses from the POS (`pos.tab.system.expenses`); the admin `ExpenseResource` is read-only.
- **Shift money page** (`/admin/shift-money`, «مصروفات وإيرادات الورديات»): pick any shift and add, edit or delete its expenses and revenues through `ShiftMoneyService`.
  - Counted cash and shortage inputs are removed (physical counting belongs to shift closing/reports).
  - With multiple terminals active, adding or editing an expense or revenue requires selecting which drawer of that shift it belongs to.
  - POS expenses (`ExpenseController`): each drawer lists its own; only the drawer that recorded an expense can edit or delete it, and only while that drawer is open.
  - Needs `shift_money.manage`; closed shifts also need `shift_money.edit_closed` (gated by `OptionalFeature::CLOSED_SHIFT_EDITS`, off by default; `ShiftMoneyService` refuses closed-shift changes while it is off) and a written reason.
  - Editing a closed shift recomputes `end_cash` (and closed drawer expected cash), `losses_amount` and `has_deficit` (the counted `real_cash` is untouched) and stamps `money_edited_at` / `money_edited_count`.

## Audit log

`App\Core\Audit\AuditLogger` writes append-only rows to `audit_logs` (the model throws on update or delete):

```php
AuditLogger::record($model, AuditAction::Updated, $old, $new, reason: '...', context: 'shift_money');
AuditLogger::updated($model, $originalTakenBeforeSave);
```

Contexts in use: `shift_money`, `pos_expense`, `order_fee`, `equipment_removed`. Admin screen: «سجل التعديلات» (`view_audit_logs`). Audit rows are also synced to the platform.

## Reports helpers

| Helper | Use |
|---|---|
| `App\Core\Orders\SalesBreakdown` | Items / fees / equipment split of sales for a query or order. |
| `App\Core\Orders\GuestStats` | Guest counts and average per guest. |
| `App\Services\Reports\ReturnsAggregates` | Refunds per shift, period or grouping. |
| `App\Services\Reports\ReportTerminalScope` | Sales point filter and user lock across all sales and money reports (`id()`, `lockedTerminalId()`, `orders()`, `money()`, `openingCash()`, `tabs()`, `unscoped()`). `id()` returns `lockedTerminalId() ?? $this->terminalId` whenever multi-terminal is enabled, overriding any UI filter, widget state, or export call for a locked user; `ShiftsReportService::shiftIdsQuery()` reads `lockedTerminalId()` too so `unscoped()` consistently bypasses every report-side lock check. Internal whole-shift calculations (`ShiftService::endShift()`, `ShiftMoneyService::recompute()`) wrap `calculateShiftStats()` in `unscoped()` so persisted `shifts.end_cash` always reflects the full shift (even if the acting locked user had no session in that shift). Widgets call `ScopesReportToTerminal::reportTerminal()` and pass `terminal` into exports; `ReportTerminalTabs::make(?Closure $shiftIds = null)` shows when 2+ sales points are in scope (or always for a locked user, disabling «الكل» and other terminals). Inventory reports, platform reports (`DriverPerformanceReport`, `KitchenPerformanceReport`, `WebOrdersReport`), and MCP AI tools stay out of scope: `BusinessServer::runMethodHandle()` runs every MCP call inside `ReportTerminalScope::unscoped()` so AI tools always see whole-shop figures regardless of user terminal lock, matching behaviour before this change. |
| `App\Terminals\UserTerminalLock` | Server-side terminal lock backed by `users.terminal_id` (nullable FK to `terminals`, `nullOnDelete()`), editable on `UserResource` only while `MULTI_TERMINAL` is enabled and never locking the vendor account. `forUser()` checks `multiTerminalEnabled()` on every call and memoizes `Terminal::exists()` per process keyed by `userId:terminalId` (with `resetCache()` for test isolation). Enforced in `ReportTerminalScope::lockedTerminalId()`/`id()`, `PeriodWithShiftFilterFormComponent` and `ShiftMoneyPage` shift dropdowns, `ShiftLogsReport` (`ShiftLoggingService::logAction()` stamps `terminal_id`, and `loadLogs()` filters shifts by `terminal_sessions` and log rows by context `terminal_id`, batch-resolved `order_id`/`expense_id` terminals, or `terminal` name), POS desk (`OrderController` props + `orders/Index.tsx` `lockedTerminalId` forcing `orders.terminal_id`), drawer open/handover/`closeOther` (`TerminalSessionService`, `TerminalController`), and `ShiftMoneyPage` / `ShiftMoneyService` (`drawerOf()` requires selecting a session when empty, «اختر منفذ البيع.») / audit tables. |
| `ExpensesRevenuesReportService` | Expenses, revenues and the computed «إيرادات الطلبات» line. |
| `CustomFeesReportService`, `EquipmentReportService` | Fee and equipment reports, net of refunds. |

::: warning Check new reports for returns
Sum net sales from `orders.total` minus refunds, not from `order_items.total` (which is before discounts), and include returns.
:::
