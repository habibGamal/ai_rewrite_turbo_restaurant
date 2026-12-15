# Roles & permissions

Permissions use **spatie/laravel-permission**. The catalogue, with Arabic labels, is `RolesAndPermissionsSeeder::permissionsCatalog()`; the admin edits roles on «الأدوار والصلاحيات».

The seeder is **additive and re-runnable** (deploy runs it every time): it creates missing permissions and roles, gives admin everything, and gives other roles only *newly introduced* defaults. It never revokes from a non-admin role, so the Roles screen stays the source of truth.

## Seeded roles

| Role | Default permissions |
|---|---|
| `admin` | Everything (except `vendor.*` and permissions of switched-off modules). |
| `cashier` | `pos.access`, `user.badge_login`, `shift.start`, `shift.end`, `terminal.open`, `terminal.close`, `order.create`, `order.complete`, `order.return`, `order.add_fees`, `order.add_equipment`, `customer.manage`, `driver.manage`, `cashier.open_drawer`, `web_order.manage`, `expense.create`, `invoice.print`, all cashier tab permissions. |
| `kitchen` | `kitchen.access` |
| `viewer` | Admin panel + all report permissions (including `view_profit` and `view_inventory_movements_report`). |
| `watcher` | Admin panel + orders, customers, inventory items and a few main reports (including `view_profit`). |

## Cashier & terminal permissions worth knowing

| Permission | Arabic label |
|---|---|
| `user.badge_login` | الدخول لنقطة البيع بالبادج |
| `terminal.open` | فتح واستلام منفذ البيع |
| `terminal.close` | إغلاق منفذ البيع الخاص به |
| `terminal.close_others` | إغلاق منفذ بيع كاشير آخر نيابةً عنه |
| `terminal.bind_device` | ربط الأجهزة بمنافذ البيع |
| `captain.manage_devices` | إدارة أجهزة الكابتن (feature-gated by captain mode) |
| `view_terminals` / `create_terminals` / `update_terminals` | عرض / إضافة / تعديل منافذ البيع |
| `order.complete` | محاسبة وإنهاء الطلب (enforced for normal orders, web orders and instant sale; see below) |
| `order.cancel` | إلغاء الطلبات |
| `order.apply_discount` | تطبيق خصم على الطلبات والأصناف |
| `order.change_items` | تعديل وحذف الأصناف بعد حفظ الطلب |
| `order.return` | مرتجع واستبدال من نقطة البيع |
| `order.direct_return` | مرتجع بدون فاتورة (بالباركود) من البيع المباشر (feature: `OptionalFeature::DIRECT_ITEM_RETURNS`, not granted to `cashier` by default) |
| `order.return_without_restock` | مرتجع تالف (بدون إرجاع للمخزن) |
| `order.return_any_age` | مرتجع طلبات أقدم من الحد المسموح |
| `order.add_fees` / `order.remove_fees` | إضافة / حذف رسوم إضافية |
| `order.add_equipment` / `order.remove_equipment` | إضافة / تقليل معدات |
| `shift_money.manage` / `shift_money.edit_closed` | مصروفات وإيرادات الورديات / المغلقة |
| `view_inventory_movements_report` | تقرير حركة المخزون |
| `view_profit` | عرض الأرباح والتكاليف في التقارير (hides profit, margin, cost of sales and net/total revenue across reports, exports and MCP while keeping sales totals visible when missing) |
| `stocktaking.view_stock_quantity` | عرض الكمية الأصلية (رصيد النظام) أثناء الجرد (without it the stocktaking create/edit form never receives the system quantity or any difference: `StocktakingVisibility::canViewStockQuantity()`; the snapshot is captured on the server at save time. View page, close dialog and print are unchanged. Granted by migration to `admin` and every role that already had a stocktaking permission) |
| `print_labels` | طباعة ملصقات الباركود (feature: label printing) |
| `view_label_templates` / `create_…` / `update_…` / `delete_label_templates` | تصميمات الملصقات |
| `use_ai_assistant` | استخدام المساعد الذكي (feature: AI assistant) |

Server-side rules enforced in `OrderController::saveOrder`, instant sale, exchanges and web orders: without `order.change_items` a saved line can't be lowered or removed; without `order.apply_discount` **and** the order type's `order.discount.type.<code>` (see «Discount per order type») no line discount can be added or raised, an order-level discount is refused, and so is a web-order discount. The order-level discount is capped at the items subtotal (100% for percent) in `OrderCalculationService`, so it never eats fees or equipment.

Badge login (`BadgeLoginController`): the badge code is the PIN (no second PIN, `users.badge_pin` is unused) and wrong codes are never limited, delayed or locked (ADR 0006, do not add a rate limiter without a new decision). Badge sessions can't open `/profile` or the admin panel.

`order.complete` gates every way of finishing an order: `OrderController::completeOrder`, `WebOrderController::completeOrder` and `InstantSaleController::store`. Without it the server refuses with «غير مسموح لك بإنهاء الطلبات» before doing any work (instant sale: HTTP 403 JSON; the two Inertia routes: `back()->withErrors(['error' => ...])`, which the payment window shows through `onError`), and the «انهاء الطلب» button is hidden in `ManageOrder.tsx` and `ManageWebOrder.tsx`, with the payment modal also closed to such users (guests-count reopen included). `collectRemaining` (receivables) is unchanged. Captain mode needs nothing extra: the captain is the real signed-in user.

## Tab permissions

Each cashier tab is a permission, managed by `App\Orders\TabPermissions`:

- `pos.tab.type.<order type code>`: one per order type row (created and deleted with the rows).
- `pos.tab.system.<name>`: system tabs `receivables` (تحصيل الآجل), `expenses` (مصاريف), `cancelled` (ملغي), `completed` (منتهي).

New tab permissions go to every role that can use the POS.

## Discount per order type

`order.apply_discount` stays the general switch; `App\Orders\DiscountTypePermissions` adds one permission per order type row, `order.discount.type.<order type code>` (label «خصم: <اسم النوع>», group «الخصم حسب نوع الطلب», a tab on the Roles screen). A user may discount an order only when both are held: `User::canApplyDiscountOn($typeCode)` (admin and vendor pass through `Gate::before`). Enforced in `OrderController::applyDiscount` and `saveOrder` (line discounts, by the order's type), `InstantSaleController::store`, the exchange lines of `InstantReturnController` and `WebOrderController::applyDiscount`. `OrderController::updateOrderType` refuses moving an order that has a discount (order-level or line) to a type the user cannot discount on. The instant sale tab payload `can.discount` is per type; the frontend helper is `canDiscountOn(user, typeCode)` (`resources/js/helpers/discountPermissions.ts`) and a cart that carries a discount the user can't give on its type can't be paid.

`OrderTypeRowObserver` creates, renames and deletes the permission with the type row; a new one is granted to `admin` and every role that holds `order.apply_discount`. The migration `2026_12_15_000001_add_discount_type_permissions` and the seeder do the same for existing types, so nothing changes until a role is unticked. Like tab permissions, those of types unavailable for the business type are hidden (`FeatureService`).

## Module and feature gating

- Module permissions (`Module::permissions()`) are denied by `Gate::before` for **everyone** while the module is off and hidden on the Roles screen.
- Feature permissions (`OptionalFeature::permissions()`) follow the same rule for their feature, the vendor included (for example `shift_money.edit_closed` while closed-shift edits are off).
- Admin bypasses policies in Filament, so **permission gating alone does not hide a screen**: module screens must also be listed in `ModuleScreens`.

## Legacy toggles

The old «صلاحيات الكاشير» settings (`allow_cashier_discounts`, `allow_cashier_cancel_orders`, `allow_cashier_item_changes`) were converted once into `order.apply_discount`, `order.cancel` and `order.change_items` on the cashier role, then deleted.
