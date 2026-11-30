# Brief: `pos:import-history` (one-off import of old POS history from Excel)

Plan doc (source of truth): https://claude.ai/artifact/ArWDkoe5Ut8oW4NH5JoxFf
Template the command must read: `history-import-template.xlsx` (sheets «تعليمات», «العملاء», «الطلبات», «أصناف الطلبات», «مطابقة الأصناف»; header row 1, a trailing " *" on required headers must be ignored when matching headers).

Repo: habibGamal/ai_rewrite_turbo_restaurant, app in `larament/`. Branch `claude/project-thread-ubfz4t` from latest `origin/master`. PR into master.

## Hard constraints
- NO migrations, NO new columns, NO Filament page, NO feature flag. Artisan command only.
- Do NOT call order/stock/shift services. Write with chunked `DB::table()->insert()` so Eloquent observers (SyncOutboxObserver, Order::creating terminal hook) never fire. Stock and `sync_outbox` must be unchanged after an import (test this).
- All user-facing text (console messages, errors, xlsx headers) in Modern Standard Arabic (فصحى), never Egyptian dialect.

## Command
`app/Console/Commands/ImportHistoryCommand.php` + services in `app/Services/HistoryImport/` (Reader, Validator, ProductMatcher, Writer, Rollback, Pusher).
```
php artisan pos:import-history --template              # write empty template xlsx (same layout as the attached file)
php artisan pos:import-history <file> --dry-run        # validate + report, write nothing
php artisan pos:import-history <file> --user=<id>      # import; refuse if any error or any unmatched product
php artisan pos:import-history --rollback=<run>
php artisan pos:import-history --push=<run>
```
Read with maatwebsite/excel (already installed).

## Rules
- Orders: old number unique in file; date `YYYY-MM-DD HH:MM` or Excel date, Africa/Cairo, before today; type = label of an existing non-web order type (reject types whose behaviour is web delivery/takeaway, see `OrderTypeCatalog::codesWithBehavior`); status مكتمل/ملغى (default مكتمل); total must equal sum(lines) − discount + tax + service within 1 EGP; payment method نقدي→cash, بطاقة→card (default cash); every order has ≥1 item line.
- Items: qty > 0 (decimals ok), price ≥ 0, item discount ≥ 0, line total = qty×price − item discount (computed). Cost: column if given, else product's current cost. `orders.profit` = total − sum(cost×qty) for completed.
- Product matching: barcode/code column (products.barcode, product_barcodes, sku) → «مطابقة الأصناف» sheet → exact name after Arabic normalisation (أإآ→ا, ة→ه, ى→ي, strip tashkeel/tatweel, collapse spaces, trim). Inactive products count. NEVER create products. Dry run prints unmatched names with line count, sales sum, 3 closest POS names (similar_text/levenshtein on normalised names) and writes `unmatched-products.xlsx` (الاسم في الملف، عدد السطور، إجمالي المبيعات، أقرب الأصناف في النظام، الصنف المطابق) next to the input file. Import refuses while unmatched > 0.
- Customers: phone normalised (Arabic digits → Latin, digits only, 7–20). Existing customer by phone reused and never modified. New customers: name from «العملاء» or order row; `created_at` = first order date.
- Days that already have live (non-imported) shifts: allowed, listed as a warning in the dry run.
- Errors: list every error with sheet, row, column, Arabic message; also write `errors.xlsx` next to the input file.

## Writing
- Deterministic UUID v5 (fixed namespace constant): orders.uuid = `history-order:<old no>`, order_items.uuid = `history-item:<old no>:<line index>`, shifts.uuid = `history-shift:<YYYY-MM-DD>`.
- One closed shift per day (reuse it if its uuid exists): start_at 00:00, end_at 23:59, business_date, closed true, start_cash 0, end_cash = real_cash = that day's cash payments of completed imported orders, has_deficit false, user_id = --user (default: first admin user). Fill any other NOT NULL shift columns sensibly (check the schema).
- Orders: shift_id, order_number 1..n per day ordered by date, status completed/cancelled, payment_status full_paid (completed) / pending (cancelled), discount/tax/service/total/profit, temp_discount_percent 0, fees_total/equipment_total 0, terminal_id null, user_id null, created_at/updated_at = order date, order_notes = notes + «رقم الطلب في النظام السابق: <n>». One payments row per completed order (method, amount = total, shift_id, created_at = order date). No payment for cancelled.
- Re-import: skip orders whose uuid exists; report the skipped count.
- One transaction per day. Progress bar.
- Run log JSON `storage/app/history-import/<run-id>.json`: file sha256, counts, date range, shift ids, created customer ids, pushed_at.

## Rollback / push
- Rollback: refuse if pushed_at set. Delete the run's shifts (FK cascade removes orders/items/payments; verify cascade in sqlite tests too), then created customers not referenced by any remaining order.
- Push: only if `PlatformConnection::active()`; call `BackfillService::queueRange(first, last)`; set pushed_at. Print a warning that it cannot be undone.

## Known quirk (do not fix, just document)
ShiftMoneyPage falls back to `Shift::latest('id')` when no shift is open, so after an import it opens on an imported day until the next real shift.

## Tests (Pest, tests/Feature/HistoryImport/)
One test per validation rule; end-to-end: import → reports-visible orders with original dates; stock (inventory_items + inventory_item_movements) and sync_outbox unchanged; re-import skips; rollback removes everything it created and keeps pre-existing customers; unmatched product blocks import; mapping sheet resolves; cancelled orders have no payment.

## Docs
`docs/dev/ops/history-import.md` (English, how to run it) + a CHANGELOG line. Run `composer review` (Pint, Pest, PHPStan) and `bash scripts/docs-check.sh`.
