# Brief: permission to hide profit in reports

Requested by Habib (2026-12-02): "i want a permission to hide/show the profit or revenue in all reports".
Scope: **profit** (profit, margin %, cost of sales / unit cost shown next to sales) **and net/total revenue
figures** (e.g. «صافي الإيراد» in the equipment report, any "net income" total). Habib's answer (2026-12-02):
total sales stay visible; ONE permission hides anything related to profit or total revenue. Keep visible:
sales totals, order totals, and the «إيرادات أخرى» cash entries cashiers record in a shift.

App: `larament/` (Laravel 11, Filament 5, Pest 4, spatie/laravel-permission). Another branch is adding
barcodes to reports in parallel: keep edits minimal and local (no reformatting of untouched code,
no reordering of columns) to limit merge conflicts.

## 1. The permission

- Name: `view_profit`. Arabic label (فصحى): `عرض الأرباح والتكاليف في التقارير`.
- Add it to `RolesAndPermissionsSeeder::permissionsCatalog()` in the reports group (next to `view_reports`),
  and to the default roles that currently get report permissions in that seeder (keep today's behaviour
  for seeded roles that see reports; do NOT give it to a pure cashier role that has no report access).
- New migration (pattern: `database/migrations/2026_11_26_000001_add_inventory_movements_report.php`):
  `firstOrCreate` the permission; give it to every existing role that holds ANY `view_*_report`
  permission or `view_reports`, plus `admin`, so nothing disappears for existing installs after upgrade;
  `forgetCachedPermissions()`. `down()` deletes the permission.
- admin role and the vendor already pass every check via `Gate::before` in `AppServiceProvider`; nothing
  to do for them.

## 2. One helper, used everywhere

Create `app/Support/ReportVisibility.php` (final class, static methods, or inject — your call, keep it tiny):

- `PROFIT_PERMISSION = 'view_profit'`
- `canViewProfit(?User $user = null): bool` — `$user ??= auth()->user()`; false when null; else `$user->can('view_profit')`.

Every place below calls this; no `can('view_profit')` string literals scattered around.

## 3. Where to hide (when `canViewProfit()` is false)

Hide = the column/stat/dataset/series is not rendered at all (not blanked, not "***").

Filament widgets in `app/Filament/Widgets/` and `app/Modules/*/Filament/Widgets/` that show profit,
margin or cost of sales, e.g. (grep `profit|ربح|هامش|cost|تكلفة` to find all):
- Stats widgets (`*Stats*.php`, `CurrentShiftMoneyInfoStats`, `PeriodShiftMoneyInfoStats`,
  `ProductsSalesStatsWidget`, `CustomersPerformanceStatsWidget`, `DailyComparisonStatsWidget`,
  `ChannelKpisWidget`, `EquipmentReportStats`, `Returns/ReturnsReportStats`, `Concerns/ReturnsStats`,
  `WebOrdersStats`, ...): drop the profit/margin `Stat::make` entries from the returned array.
- Table widgets (`*TableWidget.php`, `*Table.php`, `CategoryPerformanceWidget`, `OrderTypePerformanceWidget`,
  `CustomerOrderTypePerformanceWidget`, `ProductsSalesGroupedWidget`, ...): `->visible(fn () => ReportVisibility::canViewProfit())`
  on profit/margin/cost columns (and their summarizers go with them).
- Chart widgets (`DailyComparisonChartWidget`, `DailyPerformanceChartWidget`, `HourlyPerformanceChartWidget`, ...):
  remove profit datasets and any filter option that is only about profit (e.g. `sales_profit` option →
  drop it, and fall back to a sales-only view if it was the default).
- `TopProductsByProfitWidget`, `TopCustomersByProfitWidget`: `canView()` returns false (plus whatever
  the parent check already requires).
- Report pages in `app/Filament/Pages/Reports/` that mention profit (`ProductsSalesPerformanceReport`,
  `CustomersPerformanceReport`, `EquipmentReport`, ...): hide profit-only header widgets/tabs/sort options.
- `app/Filament/Resources/Orders/OrderResource.php`: the `profit` column/entry. `EquipmentResource` likewise if it shows profit.

Exports:
- Filament exporters in `app/Filament/Exports/` and `app/Modules/*/Filament/Exports/`: in `getColumns()`
  leave out profit/margin/unit-cost `ExportColumn`s when `! ReportVisibility::canViewProfit()`.
  (The modal is built with the signed-in user, so excluded columns never reach the column map.)
- `app/Exports/ChannelComparisonExport.php` (and any other `app/Exports/*`): drop the profit and margin
  headings and the matching row cells together.

MCP (`app/Mcp/`), acting as the signed-in user:
- In `BusinessTool::handle()`, after `run()`, when `! canViewProfit()`, recursively remove array keys that
  are profit/cost fields from the data (keys containing `profit`, `margin`, or equal to/ending in `cost`,
  `unit_cost`, `total_cost`, `cogs` — check the actual keys the tools return and keep the list explicit,
  in one constant). Also strip those keys from any `definitions`/glossary map in the envelope.
- `DescribeDataModelTool` and `RunReadonlyQueryTool`: not registered / denied for users without
  `view_profit` (the `ai_*` views expose `profit` and `cost` columns).
- Tool descriptions may stay as they are.

Out of scope (leave alone): inventory valuation reports (stock report, inventory movements, cost history,
item ledger, manufacturing yield) — they are cost-based by nature and have their own permissions;
product/purchase-invoice forms; the React POS screens (they do not show profit); legacy `turbo_resturant/`.

## 4. Tests (Pest, `larament/tests/Feature/Reports/ProfitVisibilityTest.php`)

- A role with `view_reports` + report permissions but NOT `view_profit`: profit stat absent in
  `ProductsSalesStatsWidget` (or another stats widget), profit column hidden in a table widget,
  `TopProductsByProfitWidget::canView()` false, an exporter's `getColumns()` has no profit column,
  `ChannelComparisonExport` headings have no profit/margin, an MCP business tool response has no
  `profit`/`margin` keys, `RunReadonlyQueryTool` not allowed.
- Same role WITH `view_profit`: all of the above present.
- Migration test: an existing role holding a report permission gets `view_profit` after migrating.
Follow existing test patterns under `tests/Feature/` (look at how other report/permission tests seed roles).

## 5. Docs and changelog (required by AGENTS.md)

- `docs/` user guide page about roles/permissions (Arabic, فصحى) — add a short line for the new permission;
  and the dev page that lists permissions if any (`grep -rn "view_reports" docs/`).
- `CHANGELOG.md`: one line under the unreleased section.

## 6. Quality gate

From `larament/`: `./vendor/bin/pint` on changed files, `./vendor/bin/phpstan analyse` (level 5, no new errors),
run the new test file and the existing report/MCP tests (`tests/Feature` files touching changed classes).
Base branch has ~80–86 known failing tests: no NEW failures. All UI strings in Modern Standard Arabic.
