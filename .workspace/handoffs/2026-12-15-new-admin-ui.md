# Handoff: simpler admin panel behind a god-mode switch (POS)

Date: 2026-12-15. Repo: habibGamal/ai_rewrite_turbo_restaurant (app in `larament/`), base `master`.
Spec: `.workspace/specs/new-admin-ui/brief.md`.
Audit that started it: https://claude.ai/artifact/9Y26vKacp7gPmNeRKYNQsT

## What Habib asked for
1. Audit why the Filament admin feels complex (done, page above).
2. A/B test: old panel stays for everyone; the new panel appears only where the vendor enables it in god mode.
3. Theme/CSS/font work: OMITTED for now (Habib, 2026-12-13). Do not start it unless he asks.
4. Implementation by Sonnet subagents, reviewed by Opus (Habib's choice for this work).

## Status: ALL spec phases MERGED into master
- PR #137 (merged 2026-12-15): phases 1-3. Deploy needs `php artisan migrate --force` (users.prefers_old_admin_ui).
- PR #138 (merged 2026-12-15): fix, reports/products hidden behind hub pages could not be pinned.
- Habib has not yet reported trying it on a real install beyond the pin bug. Nobody has clicked through it in a browser from a cloud session.

## How it is built (key files under larament/)
- `app/Support/AdminUi.php`: `usesNewUi(?User)`, audience `off|vendor|users|everyone` (vendor-owned settings `admin_ui_audience`, `admin_ui_user_ids`), per-user opt-out `users.prefers_old_admin_ui`, audit rows in `feature_flag_audits`.
- Vendor console section «الواجهة الجديدة للوحة التحكم (تجريبية)» in `app/Filament/Pages/VendorConsole.php`; user-menu item «الرجوع إلى الواجهة القديمة» / «تجربة الواجهة الجديدة» -> `ToggleAdminUiController` (route `filament.admin.admin-ui.toggle`).
- Navigation: `app/Filament/Navigation/NewAdminNavigation.php` (ONE map: class => group, label, sort, hidden; module classes named by string because ArchTest forbids core importing app/Modules). Applied by `AdminNavigationBuilder`, which extends the pinnable plugin's `PanelNavigationBuilder` (bound in `AppServiceProvider`). It uses the plugin's protected `getSourceItems`/`groupItems`, so a plugin upgrade can break it. Hidden items are kept with `data-new-ui-hidden` until pins are collected, then removed; `findItemByKey` keeps them so the page-header pin button works.
- Search: `app/Filament/Search/AdminGlobalSearchProvider.php` (old UI delegates to Filament default).
- Phase 2: `Pages/HomePage.php` («الرئيسية», /admin/home), `Filament/Home/AdminHome.php`, `Pages/ReportsHub.php` + `Navigation/ReportCatalog.php` («كل التقارير»). `RedirectEmptyAdminHome` sends new-UI users to home. Collapsed-groups seed: `resources/views/filament/head/new-admin-ui-seed.blade.php` (HEAD_END hook, new UI only).
- Phase 3: Settings search + `?tab=` (`Settings::TAB_*`, `Settings::tabLink()`), `Pages/AllProducts.php` + `Filament/Products/ProductTypeScreens.php` («كل المنتجات», /admin/products).
- Docs: `docs/dev/vendor.md` (full design), `docs/dev/settings.md`, `docs/admin/reports.md`, `docs/admin/products.md`, `docs/admin/settings.md`; CHANGELOG lines.

## Guard rails for whoever continues
- `tests/Feature/Filament/AdminNavigationOldUiTest.php` pins the OLD sidebar (fixture `tests/fixtures/admin-navigation-old.json`). It must pass unchanged. Regenerate only with `UPDATE_NAV_FIXTURE=1`, and only when the old menu is meant to change.
- New tests: `AdminUiSwitchTest`, `NewAdminNavigationTest`, `AdminGlobalSearchTest`, `NewAdminHomeTest`, `NewAdminSettingsAndProductsTest`.
- A new screen added later must go into `NewAdminNavigation::map()` (a test fails otherwise); a new report also into `ReportCatalog::topics()`.
- Known base failures (not ours): ShopAdminWordingTest (3), OrderReportsSearchTest (1), PaymentMethodResourceTest (1), ArchTest (~5), DirectBarcodeReturn*, OptionalFeature*, MergedInventoryRegression, OrderReturnBuilderTest, CompleteOrderActionTest. Full `pest --parallel` at #137: 22 failed / 3735 passed, none new.
- GitHub Actions do not run (account locked for billing); verify locally. Cloud: `bash larament/scripts/cloud-setup.sh` first.
- UI text in Modern Standard Arabic; never `__()` for Arabic strings; `Wording::text()` for restaurant words.

## Open / next steps (nothing in progress)
1. Habib to try it: deploy + migrate, vendor console -> «الدعم الفني فقط», click through, then «مستخدمون محددون» for chosen client users. Fix what he reports.
2. Not built from the audit: wide tables (show 5-7 key columns, rest toggleable-hidden), unified wording across OLD labels («الشفتات» vs «الورديات», «أوردرات الويب»), role-based home shortcuts beyond permission filtering, home tile defaults per role.
3. Theme (deferred by Habib): tier A polish 1-2 days, tier B 4-6 days, CSS only in `resources/css/filament/admin/theme.css` via `fi-*` hooks; avoid overriding Filament Blade views.
4. When rolled out to everyone: remove the old navigation path, the switch and the fixture test (~0.5 day).
5. Open questions from the audit still unanswered by Habib: is the grouping right (suppliers under المشتريات, users under النظام)? which home shortcuts per role?
