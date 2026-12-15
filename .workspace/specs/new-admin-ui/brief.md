# New admin panel UI behind a vendor switch (A/B test)

> Status 2026-12-15: all phases merged (PRs #137, #138). Next steps: `.workspace/handoffs/2026-12-15-new-admin-ui.md`.

Source: Habib, 2026-12-13. Audit page: https://claude.ai/artifact/9Y26vKacp7gPmNeRKYNQsT
Goal: the Filament admin panel (`/admin`) is hard to navigate. Build a simpler navigation, search,
home page and reports page, shown ONLY to users the vendor enables. Everyone else keeps today's
panel exactly as it is. NO theme / CSS / font / colour changes in this work.

## Hard rules

- Old UI must be byte-for-byte the same navigation as today: same groups, labels, order, items,
  global search behaviour, home redirect. Add a test that pins the old navigation (group + label
  + sort of every item for an admin with all modules/features on) so we can prove it.
- One panel, same URLs and routes. Do NOT create a second panel.
- All new UI text in Modern Standard Arabic (فصحى), never Egyptian dialect. Use
  `App\Modules\Wording::text()` for restaurant words (see docs/dev/modules.md); never `__()` for
  Arabic strings. `tests/Feature/Modules/ShopAdminWordingTest.php` must still pass.
- Permissions, module gating (`ModuleScreens`, `EnsureModuleScreenEnabled`) and feature gating stay
  exactly as today in both UIs. The new UI only moves/renames/hides links; it never shows a screen the
  user could not open before.
- Pinned pages (devletes/filament-pinnable-navigation, PR #115) and «طي الكل»/«توسيع الكل» keep working
  in both UIs.
- Verify Filament 5 APIs against `larament/vendor/filament/` (the skills in .claude/skills target 4.x).
- Tests: Pest. Base has ~80-86 known failing tests; judge by no NEW failures.
- Update docs (docs/dev/vendor.md + an admin/user guide page if one fits) and add a CHANGELOG.md line.

## Phase 1: the switch

- New vendor-owned setting(s): audience `off | vendor | users | everyone` (default `off`) and a list of
  user ids for `users`. Store like other vendor-owned settings (SettingKey, `isVendorOwned()`), audited like
  other vendor changes if the existing audit table fits.
- One service, e.g. `App\Support\AdminUi::usesNewUi(?User $user): bool`, memoised per request:
  off → false; vendor → only the vendor account; users → listed users + vendor; everyone → all.
  Then a per-user opt-out wins (see below).
- VendorConsole («لوحة الدعم الفني»): a section «الواجهة الجديدة للوحة التحكم (تجريبية)» with the audience
  select and a user multi-select (shown only for `users`).
- Per-user escape: a user-menu item «الرجوع إلى الواجهة القديمة» / «تجربة الواجهة الجديدة», visible only to
  users inside the audience. Persist on the user (migration, e.g. `users.prefers_old_admin_ui` boolean,
  default false). Redirect back to /admin after toggling.

## Phase 1: new navigation (new UI only)

Central map, one file (e.g. `App\Filament\Navigation\NewAdminNavigation`): class => group, label, sort,
hidden. Pick the least invasive mechanism that keeps the old UI identical (a trait on resources/pages
whose `getNavigationGroup/Label/Sort` and `shouldRegisterNavigation` consult the map when new UI is on,
or a panel-level navigation builder; check how Filament 5 and the pinnable plugin build the sidebar).
Groups in this order, groups get icons if Filament allows it with item icons (verify), all collapsed
by default except «المبيعات»; no group name starts with «إدارة»:

1. «المبيعات»: الطلبات، المرتجعات (OrderReturn)، العملاء، حسابات الشركات (CompaniesAccounts)،
   البائعون الخارجيون، مستحقات البائعين الخارجيين
2. «المنتجات»: المنتجات المصنعة، المواد الخام، المنتجات الاستهلاكية، الموديلات، الفئات، تصميمات الملصقات
3. «المشتريات»: فواتير الشراء، مرتجعات الشراء، الموردون
4. «المخزون والتصنيع»: أرصدة المخزون (InventoryItem)، أذون الصرف، أذون التحويل، الجرد، التالف، أوامر التصنيع،
   وصفات التصنيع، المخازن
5. «المال»: مصروفات وإيرادات الورديات، المصروفات، أنواع المصروفات، بنود الإيرادات
6. «التقارير»: all report pages (Phase 2 replaces them with one hub link). Shorter names, no «تقرير»
   prefix, «وردية/ورديات» always (never «شفت»), «طلبات الويب» (not «أوردرات»). Examples: «تقرير اليوم» →
   «اليوم», «تقرير فترة الشفتات» → «فترة الورديات», «تقرير مقارنة الأيام والفترات» → «مقارنة الأيام والفترات».
7. «إعدادات التشغيل»: أنواع الطلبات، طرق الدفع، الطابعات، منافذ البيع، أجهزة الكابتن، محطات المطبخ، أنواع الطاولات،
   السائقون، المناطق، المعدات، قواعد الضرائب
8. «النظام»: المستخدمون، الأدوار والصلاحيات، الإعدادات، إدارة الفروع، ربط المنصة، المساعد الذكي، سجل المساعد الذكي،
   سجل التعديلات، رفع ملف Excel / JSON
9. «الدعم الفني» (vendor only, last): لوحة الدعم الفني، معالج الإعداد، استيراد سجل الطلبات القديم، تقسيم الورديات ونقل الطلبات

Classes are listed in the audit; module screens live in app/Modules/*/Filament.

## Phase 1: global search (new UI only)

When new UI is off, global search stays as today. When on, make these searchable with a short details
line and a link to the view or edit page the user can open: products of every type (name; barcode too
when PRODUCT_BARCODES is on), orders (order number), customers (name, phone), suppliers (name, phone),
purchase invoices (number/id), categories, users (name, email). Keep queries cheap (limit results,
eager-load what details need). Respect `view_profit` (never show cost/profit in details).

## Phase 2 (new UI only): home page and reports page

- «الرئيسية» page, first in the sidebar, and `/admin` sends new-UI users there (old-UI users keep the
  current redirect). Shows: current shift status and today's key numbers (reuse existing stats services;
  hide profit without `view_profit`), alerts (low stock, failed website sync items, no open shift), and
  6-8 big shortcut tiles filtered by what the user can open: تقرير اليوم، الطلبات، إضافة منتج، فاتورة شراء جديدة،
  الجرد، مصروفات الورديات، العملاء، كل التقارير.
- «التقارير» hub page: one sidebar link replaces the report links in the new UI. Cards grouped in four
  topics: المبيعات، المال، المخزون، الفريق. Each card: name, one-line description, link; only reports the
  user can open (canAccess + module/feature gates). A search box filters cards as you type.
  Report detail pages (product / cashier details) stay unlinked as today.

## Phase 3 (new UI only): settings and products

- Settings: add a search box that filters tabs/sections, support `?tab=` deep links, and add small
  header links from related screens to their settings tab (e.g. kitchen stations → KDS tab, purchase
  invoices → purchases tab). Do not restructure the Settings form itself.
- «كل المنتجات»: one list of every product type with a type badge and type filter, search by name
  (and barcode when on). Row click opens the right type's edit/view page. Create asks the type first,
  then opens that type's create page. In the new UI it replaces the per-type product links in the
  sidebar (those pages and routes still exist).
