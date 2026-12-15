# Settings reference

Settings live in the `settings` table, read through `SettingsService` / the `setting()` helper with an in-memory cache. Keys are the `App\Enums\SettingKey` enum, which also holds each key's Arabic label, help text, default and validation rules.

Admin page: «الإعدادات» (`/admin/settings`, `manage_settings`). CLI: `php artisan settings get|set|list|reset ...`.

## Shop settings (Settings page)

### الإعدادات العامة

| Key | Label | Default | Notes |
|---|---|---|---|
| `website_url` | رابط الموقع | `http://127.0.0.1:38794` | Base URL of the linked website. Status callbacks go to `{website_url}/api/order-status`. |
| `cashier_printer_ip` | عنوان IP لطابعة الكاشير | `192.168.1.100` | Receipt printer. |
| `dine_in_service_charge` | رسوم الخدمة للطعام الداخلي | `0.12` | Fraction (0.12 = 12%). Items only. |
| `scale_barcode_prefix` | بادئة باركود الميزان | `23` | Prefix of price/weight-embedded scale barcodes. |
| `returns_max_days` | أقصى عدد أيام للمرتجع | `0` | 0 = no limit. Older returns need `order.return_any_age`. |
| `receipt_footer` | تذييل الفاتورة | Thank-you text | Printed at the end of receipts. |
| `show_payment_methods_on_receipt` | إظهار طرق الدفع في الفاتورة | `true` | Shows recorded payment methods (or «غير مدفوع») on customer receipts. |
| `receipt_show_order_word` | إظهار كلمة الطلب قبل الرقم في الإيصال | `true` | When `false` the customer receipt heading is `#<n>` instead of `Order #<n>` / `فاتورة #<n>`. `SettingsService::receiptShowOrderWord()` feeds `ReceiptView::orderHeading()` (Blade) and the shared Inertia prop `receiptShowOrderWord` read by `receiptOrderTitle()` / `useReceiptOrderTitle()` in `resources/js/lib/wording.ts`. Kitchen tickets are unchanged. |

### إعدادات المطعم / المتجر

`restaurant_name`, `restaurant_print_logo`, `restaurant_official_logo`, `restaurant_qr_logo`. The tab title reads «إعدادات المتجر» on retail installs.

### إدارة الفروع

| Key | Label | Notes |
|---|---|---|
| `node_type` | نوع النقطة الحالية | `independent` (مستقلة), `master` (رئيسية) or `slave` (فرع). See [Branches](/dev/branches). |
| `master_node_link` | رابط النقطة الرئيسية | Only for `slave`. |
| `web_api_key` | مفتاح API للموقع والفروع | Section «مفتاح الربط (API)». The `X-Api-Key` every caller must send. «توليد مفتاح» makes a 48-char hex key and saves it. `.env` `WEB_API_KEY` is only a fallback. Kept on reset-to-defaults. |
| `website_integration_token` | رمز التكامل من الموقع | Same section. Copied from the website admin; sent as `Authorization: Bearer` on status callbacks. Kept on reset-to-defaults. |

### إدارة الورديات

`allow_web_orders_shift_transfer` (نقل طلبات الويب المفتوحة إلى الوردية التالية): carry open web orders into the next shift instead of blocking shift end.

### تبويبات الكاشير

`cashier_tabs` (order, visibility of tabs) and `cashier_tabs_orientation` (`horizontal` / vertical).

### إدارة المشتريات

`costing_method`: `off` (إيقاف), `immediate` (فوري، آخر سعر), `weighted_average` (متوسط مرجح).

### شاشة المطبخ (KDS)

| Key | Default |
|---|---|
| `kds_item_tracking` | `true` |
| `kds_default_prep_minutes` | `10` |
| `kds_order_type_targets` | `{}` (minutes per order type) |
| `kds_warning_percent` | `75` |
| `kds_auto_finish_on_complete` | `true` |
| `kds_cashier_status_enabled` | `true` |
| `kds_recall_minutes` | `15` |
| `kds_new_order_sound` / `kds_change_sound` / `kds_cancel_sound` | `chime` / `bell` / `alert` |
| `kds_sound_volume` | `80` |
| `kds_reminder_seconds` | `30` (0 = off) |

### التشخيص والصيانة

Tools such as the cyclic-dependency check for manufactured product components.

## Vendor-owned settings

Not editable from the Settings page; set from the [vendor console](/dev/vendor).

| Key | Purpose |
|---|---|
| `business_type` | Business profile (locked after first order). |
| `enabled_modules` | JSON list of modules. |
| `setup_completed` | First-run wizard done. |
| `feature_*_enabled` | Optional features: revenues, custom fees, equipment, variants, outsourced orders, multi-terminal, terminal separation, deferred payment, returns, closed-shift edits, purchase barcodes, label printing, document barcodes, AI assistant, AI queries. See [Modules](/dev/modules#optional-features). |
| `max_terminals` | Maximum active sales points (1–50, default 2). |
| `web_orders_terminal_id` | Sales point that web orders belong to when sales points are separated (empty = default point). |
| `admin_ui_audience` | Who sees the [new admin UI](/dev/vendor#new-admin-ui): `off` (default), `vendor`, `users` or `everyone`. |
| `admin_ui_user_ids` | JSON list of user ids for the `users` audience (the vendor is always included). Per-user opt-out lives on `users.prefers_old_admin_ui`. |

## Purchase barcode series

Shop-editable, shown in «الإعدادات العامة» → «باركود فواتير الشراء» only while `feature_purchase_barcodes_enabled` is on.

| Key | Default | Purpose |
|---|---|---|
| `purchase_barcode_prefix` | empty | Optional letters/digits before the number (max 10, `[A-Za-z0-9]`). |
| `purchase_barcode_digits` | `4` | Zero-padded width (1–12). |
| `purchase_barcode_next_number` | `1` | Next number. Advanced under a row lock; taken codes and codes that would parse as scale labels are skipped. |

## Order number mode

Shop-editable, in «الإعدادات العامة» → «ترقيم الطلبات».

| Key | Default | Purpose |
|---|---|---|
| `order_number_mode` | `sequential` | `App\Enums\OrderNumberMode`. `sequential` continues after the highest POS-numbered order of the shift. `random` picks a free number of the shift (any order type, web orders included) starting at the width set by `order_number_random_digits` (default 3, so 100–999) and widening by one digit once every number of that width is used. `OrderRepository::getNextOrderNumber()` reads it under the shift row lock taken inside `OrderOpeningService`'s transaction, so terminals sharing a shift never get the same number; the `(shift_id, order_number)` unique index stays the backstop. Unknown stored values fall back to `sequential`. Web orders keep the website's number. |
| `order_number_random_digits` | `3` | Integer `SettingKey::ORDER_NUMBER_RANDOM_MIN_DIGITS`..`ORDER_NUMBER_RANDOM_MAX_DIGITS` (2–6); shown in «ترقيم الطلبات» only while the mode is `random`, but stored regardless. Starting width for `OrderRepository::randomOrderNumber()`; a missing or invalid stored value falls back to 3. It first tries up to 50 random picks in the width's range against the shift's used numbers and only enumerates the free numbers of that width when they all collide, then widens by one digit when none is free (no 900,000-element array per order at 6 digits). Runs inside the same shift row lock. New orders only. |

## Badge code length

Shop-editable, in «الإعدادات العامة» → «بادج الدخول».

| Key | Default | Purpose |
|---|---|---|
| `badge_code_length` | `16` | Digits in a newly issued badge (`SettingKey::BADGE_CODE_MIN_LENGTH`–`BADGE_CODE_MAX_LENGTH`, 4–32). `BadgeService::issue()` reads it and clamps out-of-range stored values. Existing badges keep working: login hashes whatever was scanned, so codes of any earlier length still match. |
| `captain_idle_minutes` | `2` | Captain mode only (`SettingKey::CAPTAIN_IDLE_MIN_MINUTES`–`CAPTAIN_IDLE_MAX_MINUTES`, 1–60; the field shows in «بادج الدخول» while the flag is on). Minutes without a touch before the cashier screens log out a badge or e-mail login on a captain station. Shared to the page as `captainMode.idleMinutes`; the timer is client-side. |

## Environment (`.env`)

| Variable | Purpose |
|---|---|
| `APP_LOCALE=ar`, `APP_TIMEZONE=Africa/Cairo` | Arabic UI, Cairo time. |
| `DB_*` | MySQL connection. |
| `QUEUE_CONNECTION=database` | Print jobs. |
| `BROADCAST_CONNECTION=reverb`, `REVERB_*`, `VITE_REVERB_*` | Real time. See [Real-time](/dev/realtime). |
| `WEB_API_KEY` | Fallback API key when the setting is empty. |
| `MANAGEMENT_SECRET_KEY` | `X-Management-Key` for `/api/management/*` (deploy, start, stop, status). |
| `OLD_DB_*` | Legacy database for `migrate:old-data`. |

## Storage, caching and adding keys

- **Database and model:** settings are stored as `(key, value)` text pairs in `settings`. `App\Models\Setting` provides `getValue()`, `setValue()`, `hasKey()`, and `getAllAsArray()`.
- **Caching:** `SettingsService::all()` caches `settings.all` for 3600 seconds (1 hour). `SettingsService::get()` memoizes keys per request or queued job (`SettingsService::flushMemo()`). Saving or deleting a `Setting` calls `Setting::invalidateCache()` (and registers a `DB::afterCommit` flush inside transactions).
- **Settings page actions:** «حفظ الإعدادات» saves shop-editable settings (and `cashier_tabs` via `CashierTabLayout`), «اختبار الطابعة» runs `PrintService::testCashierPrinter()`, and «إعادة تعيين للافتراضي» resets shop-editable keys while keeping `web_api_key`, `website_integration_token`, and vendor-owned keys untouched.
- **Adding a new setting:** add a case to `App\Enums\SettingKey` (with `defaultValue()`, `validationRules()`, `label()`, `helperText()`, `placeholder()`, and `isBooleanSetting()` / `isFeatureFlag()` / `isVendorOwned()` as needed), then add its form component in `App\Filament\Pages\Settings` (or `VendorConsole` for vendor-owned keys).
