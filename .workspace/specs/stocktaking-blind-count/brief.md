# Brief: permission to hide the system quantity during stocktaking (blind count)

Requested by Habib (2026-12-04): "when a user makes a stocktaking in the POS, we want a permission to show or hide the quantity in stock (الكمية الأصلية)".

App: `larament/` (Laravel 11, Filament 5, Pest 4). Branch `claude/project-thread-59cawi`, PR into `master`.
All UI text in Modern Standard Arabic (no Egyptian dialect).

## Permission

- Name: `stocktaking.view_stock_quantity`. Label: «عرض الكمية الأصلية (رصيد النظام) أثناء الجرد».
- Add it to `RolesAndPermissionsSeeder::permissionsCatalog()` in the same group as `view_stocktakings` … `delete_stocktakings`, right after them.
- Constant + helper, same shape as `App\Support\ReportVisibility` (PR #102): new `App\Support\StocktakingVisibility` with
  `public const STOCK_QUANTITY_PERMISSION = 'stocktaking.view_stock_quantity';` and
  `public static function canViewStockQuantity(?User $user = null): bool`.
- Migration (copy the shape of `2026_12_02_000001_add_view_profit_permission.php`): create the permission and grant it to `admin` and to every existing role that holds any of `view_stocktakings`, `create_stocktakings`, `update_stocktakings`, so existing installations see no change until the owner revokes it. `down()` deletes it. Forget the permission cache.
- Seeder role defaults: no role default besides admin (admin syncs everything already). Do not add it to `viewer`/`watcher`.

## What "blind" means

A user WITHOUT the permission must not be able to see or derive the system quantity anywhere in the stocktaking flow. Because difference = counted − system and the unit price is visible, every quantity difference and money difference also reveals it, so hide those too. Counted quantity («الكمية الفعلية»), product, unit, unit price stay visible.

The value must not reach the browser at all (not only hidden in the UI): no `stock_quantity` in the Livewire form state / snapshot, no difference totals in the state.

## Places to change (all of `larament/app` unless noted)

1. `Filament/Resources/Stocktakings/StocktakingResource.php` form
   - Blind user: do not include the `Hidden::make('stock_quantity')` field, the per-row `total` («الفرق (ج.م)») field + its `TableColumn`, the header `total` («إجمالي الفرق (ج.م)») input, and do not attach the `x-init` JS calculation (`StocktakingCalculatorService::getJavaScriptCalculation()`).
   - Server side for blind users, `stock_quantity` is filled at save time in `mutateRelationshipDataBeforeCreateUsing` / `...BeforeSaveUsing` from `StockService::getCurrentStock(product_id, warehouse_id)` of the form's warehouse:
     new item → current stock; existing item → keep its stored snapshot, unless the stocktaking's warehouse changed in this save → current stock. Then `prepareItemData()` computes `total`. Never trust a `stock_quantity` value posted by a blind user.
   - Permitted users: behaviour unchanged.
   - Make sure the stocktaking header `total` is correct after create/edit for blind users too (the page `mutateFormDataBefore*` hooks compute it from `$data['items']`; if items are saved through the relationship after that, recompute `total` from the saved items in `afterCreate()`/`afterSave()` of `CreateStocktaking`/`EditStocktaking`, for everyone, it is harmless).
   - Warehouse `afterStateUpdated`: for blind users do not write `stock_quantity`/`total` into the state.
2. `Filament/Components/Forms/StocktakingProductSelector.php` (select + `addScannedProduct`) and `Filament/Actions/Forms/StocktakingProductImporterAction.php`: for blind users do not put `stock_quantity`/`total` in new items, do not set the header `total`, remove «المخزون الحالي: X» from the success notification, and remove «المخزون: X» / «المخزون الحالي: X» from the importer option labels and descriptions. Also reword the importer modal subheading for blind users (it says the current quantities will be imported) e.g. «اختر المنتجات التي تريد إضافتها إلى الجرد.».
3. View / list:
   - `infolist()`: hide `total` («إجمالي الفرق») for blind users.
   - `table()`: hide the `total` column for blind users.
   - `RelationManagers/ItemsRelationManager.php`: hide `stock_quantity` («الكمية الاصلية»), `variance` («الفرق») and `total` («القيمة الإجمالية») columns and the فائض / عجز / لا يوجد فرق filters for blind users.
4. `Filament/Actions/CloseStocktakingAction.php` `getModalDescription()`: for blind users keep the warning that N items changed since the count, but without the snapshot/current numbers (names only).
5. Print: `Services/InvoicePrintService::getStocktakingData()` omit `stock_quantity`, `difference`, `total` per item and the «إجمالي الفرق» additional info for blind users; set a flag (e.g. `'show_stock_quantity' => false`). `resources/js/Pages/Print/InvoicePrint.tsx`: hide the الفرق and الإجمالي columns when the flag is false (keep current look when true). Check `Http/Controllers/InvoicePrintController.php` for any other path.
6. Grep for anything else in the stocktaking flow that shows `stock_quantity`, variance or the stocktaking total (exports, notifications) and gate it the same way. Out of scope: inventory reports (have their own report permissions), sync to platform, MCP.

## Tests (Pest, `larament/tests/Feature/Inventory/StocktakingBlindCountTest.php`)

- Migration/seeder: admin has the permission.
- Blind user: create page Livewire state has no `stock_quantity`; items relation manager does not render the stock/variance/total columns; infolist/table hide total; print data has no stock_quantity/difference/total.
- Blind user creating a stocktaking via the Filament create page (add a product through the selector or set `data.items`) saves `stock_quantity` = current stock from `StockService` and a correct `total`, even if a forged `stock_quantity` is posted.
- Permitted user: columns visible, behaviour unchanged.
Use existing factories / helpers from other Filament tests in `tests/Feature`.

## Docs + changelog (same PR)

- `docs/dev/permissions.md`: add the permission row (same style as `view_profit`).
- `docs/admin/users.md`: add a row in Arabic: what it does (الجرد الأعمى: بدونها لا يرى المستخدم رصيد النظام ولا الفروق أثناء الجرد ولا في عرضه أو طباعته).
- `docs/admin/inventory.md`: one sentence near «الجرد» about the blind count permission.
- `CHANGELOG.md`: one line.

## Gate

`cd larament && ./vendor/bin/pint && ./vendor/bin/pest tests/Feature/Inventory tests/Unit/Services/StocktakingServiceTest.php && ./vendor/bin/phpstan analyse` and `npm run build` must pass; then full `./vendor/bin/pest --parallel` must show no new failures vs master.
