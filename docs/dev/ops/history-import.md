# History import (`pos:import-history`)

One-off Artisan command to import historical POS orders, items, payments, closed daily shifts, and customers from an Excel workbook directly into the existing database tables.

## Modes

Run all commands from `larament/`:

```bash
php artisan pos:import-history --template
php artisan pos:import-history <file> --dry-run
php artisan pos:import-history <file> --user=<id>
php artisan pos:import-history <file> --create-missing --user=<id>
php artisan pos:import-history --rollback=<run>
php artisan pos:import-history --push=<run>
```

| Option / Argument | Purpose |
|---|---|
| `--template` | Generates an empty `.xlsx` workbook matching the expected sheets, headers, colours, dropdowns, instructions, and example rows (pass `--output=<path>` or a file argument to choose the destination). |
| `<file> --dry-run` | Validates all sheets and product matches without writing to the database. Prints counts, date range, monthly sales, live-shift warnings, errors, and unmatched products; writes `errors.xlsx` and `unmatched-products.xlsx` next to `<file>` when issues exist. |
| `<file> [--user=<id>]` | Imports validated rows into the database. Refuses if any validation error or unmatched product exists. Uses `--user=<id>` as the shift owner, defaulting to the first admin user. |
| `<file> --create-missing` | Works with `--dry-run` and the real import. Unmatched product names no longer block the import: the dry run lists them as warnings under «أصناف ستُنشأ غير مفعّلة» (same table and `unmatched-products.xlsx`, so typos can still be fixed through «مطابقة الأصناف»), and the import creates them as inactive products first. See «Creating missing products». |
| `--rollback=<run>` | Reverts an import run using its run ID or JSON path. Refused if `--push` has already run for that import. |
| `--push=<run>` | Queues the imported date range into `sync_outbox` for platform sync (`BackfillService::queueRange`). Requires an active `PlatformConnection`. Cannot be undone. |

## Large files

The reader streams the workbook row by row with OpenSpout (`App\Services\HistoryImport\Reader`). It reads only the header rows first, then reads each sheet's rows lazily while the validator works through them, so the file is never loaded into memory cell by cell. The validator keeps only the parsed orders and a few fields per item line, and the error report (`errors.xlsx`) is also written as a stream.

PhpSpreadsheet is no longer used to read the file. It refused sheets whose unpacked XML exceeded a quarter of `memory_limit` («Zip member … over the limit»), and ran out of memory on files of a few megabytes.

As a guide, a file with 100,000 orders and 300,000 item lines peaks at about 530 MB for both `--dry-run` and the real import. For bigger files, raise the limit for that one run: `php -d memory_limit=2G artisan pos:import-history <file> --dry-run`.

## What it writes

To keep stock ledgers untouched and prevent model observers (`SyncOutboxObserver`, `Order::creating` terminal hook) from firing, the importer writes via chunked `DB::table(...)->insert()` calls inside one database transaction per business day:

- **Customers (`customers`):** Matches existing customers by normalised phone number (Arabic digits converted to Latin, digits only, 7–20 digits) without modifying them. Inserts new customers from «العملاء» or order rows with `created_at` set to their first order date.
- **Shifts (`shifts`):** Creates one closed shift per business day (`start_at` at `00:00:00`, `end_at` at `23:59:00`, `closed = true`, `start_cash = 0`, `end_cash = real_cash =` that day's cash payments from completed imported orders, `has_deficit = false`). Reuses an existing imported shift for that day if its deterministic UUID already exists.
- **Orders (`orders`):** Assigns chronological `order_number` (`1..n` per day), sets `user_id = null` and `terminal_id = null`, preserves `created_at` and `updated_at` from the sheet, sets `payment_status` to `full_paid` for completed orders or `pending` for cancelled orders, computes `profit = total - sum(cost * qty)` for completed orders (`0` for cancelled), and appends `رقم الطلب في النظام السابق: <n>` to `order_notes`.
- **Order items (`order_items`):** Stores quantity, unit price, unit cost (column value or current product cost), item discount, computed line total, and item notes.
- **Payments (`payments`):** Creates one payment row (`cash` or `card`) per completed order. Cancelled orders receive no payment rows.
- **Stock and outbox:** `inventory_items`, `inventory_item_movements`, and `sync_outbox` are never modified during import.

All generated UUIDs are deterministic UUID v5 values from a fixed namespace constant (`history-shift:<YYYY-MM-DD>`, `history-order:<old no>`, `history-item:<old no>:<line index>`), so re-importing the same file skips existing orders and reports the skipped count.

## Creating missing products

With `--create-missing`, one product is created per unique normalised name (same normalisation as the matcher) before any order is written, and all matching lines use it. The products are created with `Product::create`, so `ProductObserver` assigns `product_ref`, the inventory item (quantity 0), the primary barcode and cost history. This is the only place the importer uses Eloquent. Stock quantities and movements are still untouched. If a platform connection is active, the observers queue the new products (and the category) to `sync_outbox`; orders, shifts, items and payments are still never queued.

| Field | Value |
|---|---|
| `name` | First spelling seen in the file |
| `is_active` / `legacy` / `type` | `false` / `true` / `consumable` |
| `unit` | `piece` (the form has no default; same as the product factory) |
| `category` | «أصناف النظام السابق», reused if it exists, otherwise created by the run |
| `price` | Most frequent unit price for that name in the file (ties: the latest order) |
| `cost` | Average of the file's cost column for that name, `0` if none |
| `barcode` | The file's code only if exactly one distinct value was given for that name and no product, SKU or extra barcode already uses it; otherwise `null` |

Order lines with an empty cost column take the new product's cost, so profit follows as usual. Inactive products match normally, so a later import finds the products created by an earlier run and does not duplicate them.

## Run log

Each import writes a JSON run log to `storage/app/history-import/<run-id>.json` containing:

- `run_id`, `created_at`, `file`, and `file_sha256`
- `counts` (orders, skipped orders, items, payments, shifts, created customers, matched customers, created products)
- `date_range` (`from` and `to`)
- `shift_ids`, `reused_shift_order_ids`, `order_ids`, `created_customer_ids`, `created_product_ids`, and `created_category_id` (`null` when the category already existed)
- `pushed_at` and `rolled_back_at`

## Rollback and push rules

- **Rollback (`--rollback=<run>`):** Refuses if `pushed_at` is set, the run was already rolled back, or a later run added orders into any of the run's created shifts (roll back newer runs first, newest to oldest). Deletes the run's created shifts inside a transaction (database `ON DELETE CASCADE` removes their orders, items, and payments; any orders added to pre-existing reused shifts are deleted explicitly and shift cash totals are recalculated), then deletes created customers that are not referenced by any remaining order. Created products are deleted only when no `order_items` row references them any more (`order_items.product_id` is `ON DELETE CASCADE`, so deleting a product used by another run would destroy that run's lines), together with their inventory item and barcode rows; the «أصناف النظام السابق» category is deleted only if this run created it and it is now empty. Rolling back the newest run first therefore keeps a product that an earlier run still uses.
- **Push (`--push=<run>`):** Prints a warning that pushing cannot be undone, checks `PlatformConnection::active()`, calls `BackfillService::queueCatalog()` (so the platform has any created products first) and then `BackfillService::queueRange(from, to)`, and records `pushed_at` in the run log.

## Known quirk

`ShiftMoneyPage` falls back to `Shift::latest('id')` when no shift is open. Immediately after a history import (while no live shift is open), opening the shift money screen defaults to the last imported shift until the next live shift is opened.
