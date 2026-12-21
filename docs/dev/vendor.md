# Vendor account & console

Every install has one hidden **vendor** account (the seller of the system, "god mode"). It is the only account that can choose the business type, modules and paid features.

## Create it or reset its password

```bash
php artisan pos:vendor
# Vendor account created.
# | Email             | Password         |
# | support@pos.local | 7hQk2...         |
# Store this password now; it is not shown again.

php artisan pos:vendor --email=you@example.com --password='a-strong-password'
```

- Default email `support@pos.local`; a random 16-character password is printed when `--password` is omitted (minimum 8 characters).
- Running it again resets the password (and restores the account if it was soft-deleted).
- The password is per install. Email reset is planned for later.

## How it stays hidden

| Mechanism | Effect |
|---|---|
| `users.is_vendor` + `HidesVendorScope` global scope | The vendor never appears in user lists, counts or selects. Primary-key lookups and eager `belongsTo` still resolve, so records the vendor created show the name «الدعم الفني». |
| `withVendor()` / `onlyVendor()` query macros | Explicit access when code needs it. |
| `vendor-aware` auth provider | Lets the vendor log in despite the scope. |
| `Gate::before` | `vendor.*` abilities are **only** for the vendor (admin does not get them). The vendor passes every other ability, except permissions of switched-off modules. |

## Vendor console

Filament page «لوحة الدعم الفني» at `/admin/vendor-console` (`vendor.console`), group «إدارة النظام» (or «الدعم الفني» in the new UI). Sections:

1. **نوع النشاط**: the business type (read-only once an order exists).
2. **الوحدات**: module switches. Some refuse to turn off while they still have open data.
3. **المميزات**: optional features (revenues, custom fees, equipment, variants, outsourced orders, multiple sales points, deferred payment, returns, closed-shift edits, purchase barcodes, label printing, document barcodes, product barcodes (barcode shown and searchable in all product lists, document lines, product pickers and the cashier search), AI assistant, AI direct queries, local reports limited to this month (reports over the LAN only reach the current month, see [Modules](/dev/modules#local-reports-limited-to-this-month)); full list in [Modules](/dev/modules#optional-features)). All are off on a fresh install. Multi-terminal also sets `max_terminals` (1-50) and refuses to switch off while a sales point is open or during a shift that used them. With multi-terminal on, the vendor can also turn on **sales point separation** and pick the sales point web orders belong to (`web_orders_terminal_id`).
4. **الواجهة الجديدة للوحة التحكم (تجريبية)**: who sees the [new admin UI](#new-admin-ui) (`admin_ui_audience`, plus a user multi-select for `users`, `admin_ui_user_ids`).
5. **Change log**: every switch with time, old and new value and the user (stored in `feature_flag_audits`, including the two admin UI settings).

Vendor-owned settings (`SettingKey::isVendorOwned()`) are not shown, saved or reset by the shop's Settings page, and the `settings` artisan command refuses them.

## New admin UI

An A/B test of a simpler admin panel. One panel, same URLs, routes, permissions, module and feature gating; only the sidebar and the global search differ, and only for users the vendor enables. Everyone else keeps today's panel exactly as it is (`tests/Feature/Filament/AdminNavigationOldUiTest.php` pins every sidebar item's group, label and sort). No theme, CSS or font changes.

**Audience** (`admin_ui_audience`, vendor-owned, default `off`): `off` nobody, `vendor` only the vendor account, `users` the users picked in the console plus the vendor, `everyone` all panel users. `App\Support\AdminUi::usesNewUi(?User)` decides (memoised per request): audience first, then the per-user opt-out wins.

**Per-user switch:** users inside the audience get a user-menu item «الرجوع إلى الواجهة القديمة» (or «تجربة الواجهة الجديدة» after opting out). It `POST`s to `filament.admin.admin-ui.toggle` (`ToggleAdminUiController`), stores `users.prefers_old_admin_ui` and redirects to `/admin`. Users outside the audience never see the item and get a 403 on the route.

**Navigation:** `App\Filament\Navigation\NewAdminNavigation` is the single map (class => group, label, sort, hidden). `AdminNavigationBuilder` extends the pinnable sidebar's `PanelNavigationBuilder` (bound in `AppServiceProvider`) and applies the map only for new-UI users, after the parent has applied permissions, module and feature gating, so the new UI can only regroup, rename and hide the items already offered and never reveals a screen. Screens and resources are untouched (no trait on them). Pins and «طي الكل» / «توسيع الكل» key on the screen class and group label, so they work in both UIs. Groups, in order: المبيعات، المنتجات، المشتريات، المخزون والتصنيع، المال، التقارير، إعدادات التشغيل، النظام، الدعم الفني (vendor only, last). Each has an icon; all start collapsed except المبيعات. The one-time seed (`collapsedGroups` and Filament's `filament:sidebar:collapsed_groups`, key `adminUiNavSeed`) is `resources/views/filament/head/new-admin-ui-seed.blade.php`, a `HEAD_END` render hook for new-UI users only, so it runs before Alpine's sidebar store reads localStorage; the sidebar view `collapse-controls.blade.php` is the same HTML in both UIs. To add a screen to the new menu, add it to `NewAdminNavigation::map()`; a test fails while a menu item is unmapped. A `hidden` screen is not dropped: the builder marks it `data-new-ui-hidden`, lets the parent collect pins, then removes it from its group, so a pinned hidden screen still shows in «المثبتة». `findItemByKey()` keeps hidden screens, so the page-header pin button works on a report opened from the hub.

**Home and reports hub (phase 2):** `HomePage` («الرئيسية», `/admin/home`) is registered only for new-UI users (`shouldRegisterNavigation()`), has no group and sorts first; it is deliberately not in the `NewAdminNavigation` map. `RedirectEmptyAdminHome` sends new-UI users from `/admin` to it; old-UI users keep the previous redirect, and an old-UI user who opens `/admin/home` or `/admin/reports` is redirected to `/admin`. Content comes from `App\Filament\Home\AdminHome`: the current shift and today's numbers (`ShiftsReportService::calculateShiftStats` / `calculateOrderStats`, only when the user can open `CurrentShiftReport`, profit only with `view_profit`), alerts (no open shift; low stock, same rule as the balances «low stock» filter, only with access to `InventoryItemResource`; failed rows of `website_sync_items`, only while the web orders module is on and the user can open its report) and up to eight tiles, each shown only when `ModuleScreens::allows()` and the screen's own `canAccess()` / `canCreate()` pass. `ReportsHub` («كل التقارير») is the only item left in the «التقارير» group: `NewAdminNavigation::map()` marks every report `hidden` (their pages and routes stay). `ReportCatalog` groups the reports in four topics (المبيعات، المال، المخزون، الفريق) with a description each and lists only those the user can open; module-owned reports are named by string (ArchTest). The hub link is hidden for a user with no report; the page then shows an empty state. The search box is client-side Alpine (Arabic letters normalised). To add a report, add it to `NewAdminNavigation::map()` and to `ReportCatalog::topics()`; a test fails if they differ. Tests: `tests/Feature/Filament/NewAdminHomeTest.php`.

**Settings and all products (phase 3):** Both are new-UI only; the old UI's Settings page is unchanged (same tab keys and markup).
- *Settings:* the form is not restructured. In the new UI, `resources/views/filament/pages/settings.blade.php` adds a client-side search box (Alpine) that hides tabs and sections that do not match, and never changes the form state, so every field still saves. Each tab gets a stable `?tab=` name through `Settings::tabKey()` (`Settings::TAB_*`: `general`, `restaurant`, `branches`, `shifts`, `cashier`, `purchases`, `kds`, `diagnostics`); the old UI keeps Filament's label-derived keys. `Settings::tabLink($tab, $label)` is the small header action «إعدادات ...» used on kitchen stations (KDS tab) and purchase invoices (purchases tab); it shows only in the new UI and only to a user who can open Settings. There is no link for terminals or shifts: the shifts tab holds only the web-order shift-transfer switch, which does not belong to a screen in the sidebar.
- *«كل المنتجات»:* `AllProducts` (`/admin/products`) is a page with a table, not a resource: the three product resources own the `Product` model, its policy and the create/edit/view pages, and this screen only lists and routes to them. `ProductTypeScreens` maps each `ProductType` to its resource (module resources by string, ArchTest) and keeps only the types the user can open (`ModuleScreens::allows()` and the resource's `canAccess()`). A row opens the type's edit page, else its view page, else nothing. «منتج جديد» asks for the type (only types the user may create) and redirects to that type's create page. Search is by name, and by primary or alternate barcode while `product_barcodes` is on (`ProductBarcodeSearch`). No cost or profit column. It is first in «المنتجات» and the three per-type links are `hidden` in the map (their pages and routes stay). An old-UI user who opens the URL is redirected to `/admin`. The home «إضافة منتج» tile still opens the first create page the user may use directly. Tests: `tests/Feature/Filament/NewAdminSettingsAndProductsTest.php`.

**Global search:** `AdminGlobalSearchProvider` is the panel's provider. For the old UI it delegates to Filament's `DefaultGlobalSearchProvider`. For the new UI it searches products of every type (name, plus barcode while `product_barcodes` is on), orders (number), customers and suppliers (name, phone), purchase invoices (number), categories and users (name, email), five hits per category, each linked to a view or edit page the user can open (policy and module gating). Details never include cost or profit.

## First-run setup wizard

«معالج الإعداد» (`SetupWizard`) shows for the vendor until setup is completed. Steps: **النشاط** (business type), **الوحدات** (modules), **بيانات المتجر** (shop name and details). It applies the type's defaults (active order types, a table type for restaurants) and sets `setup_completed`.

The CLI equivalent:

```bash
php artisan pos:profile                 # show type and modules
php artisan pos:profile fashion         # set type, reset modules to its defaults
php artisan pos:profile cafe --keep-modules
```

## Typical install checklist

1. Deploy and migrate ([Deployment](/dev/ops/deployment)).
2. `php artisan pos:vendor` and keep the password.
3. Log in as the vendor, run the setup wizard.
4. Turn on extra modules or features the customer paid for. Deferred payment and returns are off by default, so switch them on if the shop needs them.
5. Change the seeded admin password and create the shop's users.
6. If the shop has a website: set the [API key and integration token](/dev/website-integration#setup).
