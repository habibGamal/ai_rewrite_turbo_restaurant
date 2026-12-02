# Brief: show product barcodes in reports and cashier screens

Requested by Habib (2026-12-02): "in POS show the barcode of the products (a feature god mode turns on) in all reports and in cashier screens (at the items of the order)."

App: `larament/`. Branch: `claude/project-thread-o28slq` (from origin/master). PR into `master`.
All UI text in Modern Standard Arabic (no Egyptian dialect). Use `Wording::text()` only where restaurant words appear; never `__()` for Arabic strings.
Another thread is adding a profit/revenue permission to the same reports at the same time: keep every report change small (add a column, do not reorder or restructure tables) to limit merge conflicts.

## 1. Vendor god-mode flag (copy how DOCUMENT_BARCODES / CLOSED_SHIFT_EDITS are wired)

- `OptionalFeature::PRODUCT_BARCODES = 'feature_product_barcodes_enabled'`, short key `product_barcodes`, `permissions()` = `[]`, add to `fromKey()`, `disabledErrorMessage()`: «ميزة إظهار باركود الأصناف غير مفعلة حالياً.»
- `SettingKey::FEATURE_PRODUCT_BARCODES_ENABLED`: default `'false'`, stored boolean rules, boolean setting, feature flag (vendor-owned).
  - label: «إظهار باركود الأصناف في التقارير وشاشات الكاشير»
  - helper text: «يضيف عمود الباركود إلى تقارير الأصناف، ويعرض باركود كل صنف تحت اسمه في سطور الطلب بشاشات الكاشير. لكل متغير (مقاس/لون) باركوده الخاص.»
- `FeatureService::productBarcodesEnabled()`; add `'product_barcodes'` to `toInertiaProps()` and to the TS `features` type.
- Make sure it shows in the vendor console like the other standalone features (check VendorConsole and any test that lists every flag, e.g. `tests/Feature/Features/OptionalFeatureMigrationTest.php`).
- Off = invisible everywhere (no column, no toggle in table column manager, no text in cashier).

## 2. Reports: «الباركود» column

Barcode source: `products.barcode` (the primary barcode). Variants are product rows with their own barcode, so this covers them. Empty barcode shows «—» (or blank, follow table convention).

Add a `TextColumn` «الباركود» right after the product name, `->visible(fn () => app(FeatureService::class)->productBarcodesEnabled())`, searchable when the table query makes that cheap, copyable is nice. A small shared helper (e.g. `App\Filament\Components\Tables\ProductBarcodeColumn::make($name)`) is preferred over copy-paste.

Every report table that lists products/order lines, at least:
- `ProductsSalesTableWidget` (products sales performance report)
- `StockReportTable` (+ `StockReportExporter`)
- `InventoryItemsTableWidget` (inventory movements report)
- `ItemLedgerReportTable` (+ exporter)
- `CostHistoryReportTable` (+ exporter)
- `InventoryDocumentReportTable` (+ exporter) if it lists product lines
- `CashierItemChangesTableWidget`
- `Returns/ReturnedProductsTable`, `Returns/ReturnLinesTable` (product lines only)
- `ChannelProductsWidget` (blade view `filament.widgets.channel-products`) and `ProductsSalesGroupedWidget` if they list products
- Module reports: `Restaurant/.../KitchenPerformanceSlowestProductsWidget`, `KitchenPerformanceWasteCandidatesWidget`, `Manufacturing/.../ManufacturingYieldReportTable` (+ exporter), and any other report table you find that lists products (grep `app/Filament/Widgets`, `app/Modules/*/Filament/Widgets`).
- Charts (TopProductsBy*) and group-level tables (ProductGroupSalesWidget) are out of scope.
- Exporters: include the barcode column only when the flag is on.

SQL rules: when a service builds aggregated SQL, add `products.barcode` to the select AND to the GROUP BY (group by the column/alias, never a repeated compound expression: MariaDB ONLY_FULL_GROUP_BY, see PR #87). Tests run on SQLite, which does not enforce this, so be careful.

## 3. Cashier screens: barcode on order item lines

- Order item payload sent to React (ManageOrder, ManageWebOrder, instant sale cart, anything that renders `OrderItem.tsx` or instant cart lines) must carry the product barcode (e.g. `barcode` on the item or `product.barcode`); add it to the TS types.
- `resources/js/Components/Orders/OrderItem.tsx` and the instant-sale cart line: when `features.product_barcodes` is true, show the barcode under the item name, small, muted, monospace / `dir="ltr"`. Nothing rendered when off or empty.
- Do not change receipts/kitchen prints.
- `PosRestaurantWordsTest` must stay green.

## 4. Tests (Pest)

- Flag defaults off; `features.product_barcodes` Inertia prop follows the flag.
- For 2-3 report widgets (products sales, stock, item ledger): column hidden when off, visible and shows the barcode when on (`assertTableColumnVisible` / `assertTableColumnHidden` / `assertCanSeeTableRecords` + `assertSee`).
- Order page payload includes the item barcode.
- Judge by no new failures (base has ~80 known failures). Run `./vendor/bin/pint`, `./vendor/bin/phpstan analyse`, `npm run build` (tsc).

## 5. Docs

- `docs/` user guide page that lists vendor/god-mode features (grep for «إظهار الباركود وطباعة الملصقات في المستندات» to find it) and `docs/dev/modules.md` OptionalFeature list.
- One line in `CHANGELOG.md` (Unreleased).
- Run `bash scripts/docs-check.sh` from repo root.
