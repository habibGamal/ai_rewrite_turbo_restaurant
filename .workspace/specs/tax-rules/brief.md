# Brief: custom tax rules by category and order type

Requested by Habib (2026-12-03): "a custom tax percentage on specific categories and specific order types, toggled via god mode. Example: 14% on pastries in dine-in, 10% on drinks in takeaway. Configured from one page where I pick categories, order types and a percent, and can add more rules."
Plan doc (approved as written, all 8 recommendations accepted): https://claude.ai/artifact/PAQ7yKB2LANfTp5t8CKsRU

App: `larament/`. PRs into `master`. All UI text in Modern Standard Arabic (no Egyptian dialect). Use `Wording::text()` for restaurant words; never `__()` for Arabic strings.
Each PR must update the matching `docs/` page and add a line to `CHANGELOG.md`. Judge tests by "no new failures" (base has ~80-86 known failures).

## Facts today (master 2287363)

- `orders.tax` exists and is read by `SalesBreakdown`, receipts (`resources/views/print/receipt-footer.blade.php`, `receipt-template.blade.php`, `Components/Print/ReceiptTemplate.tsx`, `PartialReceiptTemplate.tsx`), exporters, `ChannelPerformanceReportService`, sync (`Sync/Builders/OrderBuilder.php`, `DaySummaryBuilder.php`), MCP view `ai_orders`. Always 0: `OrderCalculationService::TAX_RATE = 0.0`, `resources/js/utils/orderCalculations.ts` does `subTotal * 0`.
- No global tax setting exists.
- Categories are a tree (`categories.parent_id`). Order types are rows in `order_types`; `orders.type` stores the code.
- Profit = total − items cost − equipment cost (`OrderCalculationService::calculateProfit`).
- `ReturnRefundCalculator` splits `order.tax` over lines by gross value.
- Web orders (`Modules/WebOrders/Services/WebApiService.php`) store the tax the website sent.

## Approved decisions

1. Exclusive pricing: tax is added on top of the menu price.
2. One rate per line. A line matches a rule when the order's type is in the rule's order types AND (the product's category or any ancestor is in the rule's categories, OR the rule is "all categories"). Several matches: the rule naming the closest category wins (own category > parent > grandparent > "all categories"). Two ACTIVE rules naming the same category (or both "all categories") for the same order type are refused on save. Rates never stack. No match = 0%. A 0% rule is allowed (exemption).
3. Tax base = line net value: price × qty − item discount − the line's share of the order-level discount (fixed or percent, spread by net value like ReturnRefundCalculator). Line tax rounded to 2 decimals. `orders.tax` = sum of line tax.
4. Service charge, delivery fee, custom fees and equipment are NOT taxed.
5. Web orders keep the website's tax unchanged; web order types (web_takeaway / web_delivery behaviours, WebOrders module) are NOT offered in the rule picker and the calculator never applies rules to them.
6. Rules are edited by the shop admin with permission `manage_tax_rules` (admin role by default), once the vendor turns the feature on.
7. New tax report with Excel export.
8. Receipt shows one tax line per rate (e.g. «ضريبة 14%» 28.00 and «ضريبة 10%» 5.00); hidden when tax is 0 or feature off.

Feature off: page 404 + hidden from menu, cashier tax row hidden, receipt line hidden, report hidden, calculator ignores rules (tax 0 for open orders on their next recompute). Completed orders keep their stored tax and reports still show it.

---

## PR 1: foundation (branch `claude/project-thread-53xn24`)

- `OptionalFeature::TAX_RULES = 'feature_tax_rules_enabled'`, short key `tax_rules`, standalone, default off, `permissions()` = `['manage_tax_rules', 'view_tax_report']`. Wire it exactly like PRODUCT_BARCODES (SettingKey case, default `'false'`, stored boolean rules, label «ضرائب مخصصة حسب الفئة ونوع الطلب», helper «يتيح تحديد نسبة ضريبة لكل مجموعة من الفئات وأنواع الطلبات، مثل 14% على المعجنات في الصالة.», `FeatureService::taxRulesEnabled()`, `toInertiaProps()` + TS features type, vendor console, flag-listing tests, `disabledErrorMessage()` «ميزة الضرائب المخصصة غير مفعلة حالياً.»). Add permissions to the seeder/migration the way other feature permissions were added (admin gets them).
- Migrations:
  - `tax_rules`: id, uuid (HasSyncUuid like Category), name nullable string, rate decimal(5,2), all_categories bool default false, is_active bool default true, timestamps, softDeletes.
  - `tax_rule_category`: tax_rule_id FK cascade, category_id FK cascade, unique pair.
  - `tax_rule_order_type`: tax_rule_id FK cascade, order_type_id FK (order_types) cascade, unique pair.
  - `order_items`: tax_rate decimal(5,2) default 0, tax_amount decimal(12,2) default 0, tax_rule_id unsignedBigInteger nullable (no FK, rules are soft-deleted).
- Model `App\Models\TaxRule` (categories(), orderTypes() belongsToMany; scope active). `OrderItem` fillable/casts for the new columns.
- `App\Services\Tax\TaxRuleResolver`:
  - `rateFor(int $categoryId|null, string $orderTypeCode): array{rate: float, rule_id: int|null}`; loads active rules once per request (memoize; clear when rules are saved), walks the category ancestor chain, applies decision 2. Returns 0/null when the feature is off or the order type belongs to the WebOrders module.
  - `ratesForOrderType(string $code): array<int categoryId, float rate>` for every category (used by the cashier screen in PR 3).
  - `conflicts(array $rules): list<array{category: string, order_type: string}>` used by the page in PR 2 (pure; works on unsaved input).
- `OrderCalculationService::calculateOrderTotals`: replace the constant with per-line tax per decision 3; write tax_rate, tax_amount, tax_rule_id on each item (bulk update, only when changed); `tax` = sum. Only for orders whose behaviour `recalculatesTotals()` (do not touch web orders: their `tax` comes from the website). Remove TAX_RATE.
- Profit: `calculateProfit` subtracts `$order->tax` too (tax is not income). Check `DaySummaryBuilder` netTotal already subtracts tax: keep consistent, don't double subtract.
- `ReturnRefundCalculator`: tax share per line = that line's `tax_amount` × returned qty / line qty (fall back to the old gross split when every line has tax_amount 0 but order.tax > 0, e.g. imported/web orders).
- Pest tests (`tests/Feature/Tax/…`): ancestor matching, closest category wins, all-categories fallback, 0% exemption, inactive ignored, feature off → 0, web order types ignored, item discount + order fixed/percent discount bases, rounding, profit excludes tax, returns refund per-line tax, completed order unaffected by later rule edit, `conflicts()` cases.
- Docs: `docs/dev/money.md` section on tax rules; CHANGELOG line.

## PR 2: rules page (branch `claude/project-thread-53xn24-tax-page`, from PR 1's branch)

- Filament page `App\Filament\Pages\TaxRules` (slug `tax-rules`), title/nav «قواعد الضرائب», in the settings navigation group next to Settings. One form, a Repeater bound to all rules (add «إضافة قاعدة», delete, reorder not needed), one «حفظ» action that saves all in a transaction (create/update/soft-delete).
  - «اسم القاعدة» TextInput optional (placeholder «ضريبة 14%»).
  - «كل الفئات» Toggle; «الفئات» multi Select (or SelectTree if already used) of categories showing full path «مخبوزات › معجنات»; required unless «كل الفئات».
  - «أنواع الطلبات» multi Select, required, options = active order types of enabled modules excluding WebOrders types (use OrderTypeCatalog).
  - «نسبة الضريبة %» numeric 0–100, step 0.01, required.
  - «مفعّلة» Toggle default on.
  - Validation via `TaxRuleResolver::conflicts()`: error naming the pair: «الفئة «X» مع نوع الطلب «Y» موجودة في أكثر من قاعدة مفعّلة.»
  - Read-only preview under the repeater: table of categories × order types showing the effective rate (computed from the unsaved form state with the same resolver logic).
- Gate: `ModuleScreens::featureMap()` TaxRules => OptionalFeature::TAX_RULES; `canAccess()` requires `manage_tax_rules`.
- Audit each save with `AuditLogger` (context `tax_rule`, old/new values per rule).
- Clear the resolver memo after save.
- Tests: Livewire page tests (create two rules, conflict refused, soft delete, feature off 404, no permission 403), and the wording leak test (`ShopAdminWordingTest`) must stay green.
- Docs: Arabic user guide page for «قواعد الضرائب» under docs/ (follow docs/dev/style-guide.md) + CHANGELOG.

## PR 3: cashier and receipts (branch `claude/project-thread-53xn24-tax-pos`, from PR 1's branch)

- ManageOrder (and PaymentModal) Inertia props: `taxRates` = `TaxRuleResolver::ratesForOrderType($order->type)` (category id → percent) and products' `category_id` already in the payload (verify). Only when feature on; otherwise empty.
- `orderCalculations.ts`: per-line tax mirroring the server (net after item discount and order-discount share, rounded to 2 decimals per line, sum). Add a parity test: a PHP test producing fixtures or a Vitest test with the same numbers as a Pest case; at least make the algorithm identical and document it.
- Tax row in ManageOrder and PaymentModal shown only when feature on and tax > 0.
- Receipts: blade (`receipt-footer`, `receipt-template`) and React (`ReceiptTemplate.tsx`, `PartialReceiptTemplate.tsx`): replace the single «الضريبة» row with one row per rate «ضريبة 14%» (group order items by tax_rate where tax_amount > 0); hide when order.tax is 0. Web orders (tax from website, no per-line tax): keep a single «الضريبة» row when order.tax > 0. Add a `tax_lines` entry to `ReceiptView`.
- Tests: receipt view lines, hidden when 0.
- Docs + CHANGELOG.

## PR 4: reports, sync, MCP (branch `claude/project-thread-53xn24-tax-reports`, after PR 1 is merged or from it)

- New report page «تقرير الضرائب» (permission `view_tax_report`, featureMap TAX_RULES), with the standard period filter and terminal tabs like other reports: summary by rate (taxable net sales, tax), table by rule, by category, by order type; returned tax subtracted (from order_return_items tax share); Excel export. Group SQL by select alias (MariaDB ONLY_FULL_GROUP_BY, PR #87).
- Products sales report: tax column (visible only when feature on).
- Returns report: refunded tax column (feature on).
- Sync: `OrderBuilder` item lines add `tax_rate`, `tax_amount` (Payload::money). Platform ingestion is a separate follow-up.
- MCP: new migration recreating `ai_order_items` with `tax_rate`, `tax_amount` via `AiViews::installAvailable()`; describe columns; glossary entry.
- Profit-visibility (`view_profit`): net revenue figures must exclude tax.
- Docs (user guide report page, `docs/dev/money.md`) + CHANGELOG.
