# Brief 2: product barcode visible and searchable everywhere

Follow-up to PR #103 (merged). Habib (2026-12-04): "if the POS uses the barcodes feature («إظهار باركود الأصناف في التقارير وشاشات الكاشير») then in all pages that have product items the barcode should appear and be searchable everywhere, like عناصر المخزون, the order show page in Filament (order items), ..."

App: `larament/`. Branch `claude/project-thread-o28slq` (already at origin/master). PR into `master`. UI text in Modern Standard Arabic.
Gate: `OptionalFeature::PRODUCT_BARCODES` / `FeatureService::productBarcodesEnabled()`. Off = nothing changes, invisible.
Reuse `App\Filament\Components\Tables\ProductBarcodeColumn` (make it support relation names such as `product.barcode`, and a search that matches `products.barcode` and ideally the alternate codes in `product_barcodes`). Do not duplicate it.

## 1. Filament tables that list products or product lines
Add a «الباركود» column right after the product name, searchable, visible only when the flag is on. At least:
- `InventoryItems/InventoryItemResource` (عناصر المخزون) and its `UsedInProductsRelationManager`
- `Orders/RelationManagers/ItemsRelationManager` and `KitchenItemsRelationManager` (order view page). Also the order view infolist if it lists items.
- `OrderReturns` (return lines on view/list), `PurchaseInvoices`, `ReturnPurchaseInvoices`, `StockIssues`, `StockTransfers`, `Stocktakings`, `Wastes` relation managers (items)
- Product list resources: `ConsumableProducts`, `ProductGroups` (variants relation manager), Manufacturing `RawMaterialProducts` / `ManufacturedProducts` (they already have a barcode column; make it searchable), Manufacturing orders/recipes item tables, and any other product resource (grep `app/Filament/Resources`, `app/Modules/*/Filament/Resources`). If a product resource already always shows barcode, leave it always on (do not hide an existing column).
- Any remaining table found by grepping `product.name` / `product_name` in `app/Filament` and `app/Modules/*/Filament` that PR #103 did not cover.

## 2. Document forms (repeaters)
`DocumentBarcodeField::enabled()` should also be true when PRODUCT_BARCODES is on (barcode shown in purchase invoice / purchase return / stock issue / transfer / waste lines, and stocktaking lines if it has a repeater). Keep its "spread in, never ->visible()" rule. The print-labels button stays tied to DOCUMENT_BARCODES + LABEL_PRINTING.

## 3. Product pickers (search)
When the flag is on, every product select in Filament (`ProductSelector`, `StocktakingProductSelector`, `Select::make('product_id')` in manufacturing resources and report filters) must find a product by typing or scanning its barcode (primary or alternate), and show the barcode in the option label. Keep option loading fast and do not regress current behaviour.

## 4. POS (React)
- Cashier product search box (`Categories.tsx` local filter and the remote `searchProducts` endpoint) matches barcode when the flag is on (check what it does now; scanning already works through the scanner hook).
- Any other POS screen listing order items or products that does not show the barcode yet shows it under the name when the flag is on.
- Receipts and kitchen prints stay unchanged.

## 5. Tests, checks, docs
- Pest: flag off = column hidden; flag on = visible and searchable by barcode, for InventoryItemResource and the order ItemsRelationManager at least; ProductSelector search by barcode.
- `./vendor/bin/pint`, `./vendor/bin/phpstan analyse` (no new errors), `npm run build`, affected Pest files. Base has known failing tests: judge by no new failures.
- Update the docs pages touched in PR #103 (`docs/admin/reports.md`, `docs/guide/cashier.md`, `docs/dev/modules.md`, `docs/dev/vendor.md`, plus the admin page covering عناصر المخزون) and the helper text of `SettingKey::FEATURE_PRODUCT_BARCODES_ENABLED` to say it now covers all product lists and searches. One CHANGELOG line. `bash scripts/docs-check.sh`.
