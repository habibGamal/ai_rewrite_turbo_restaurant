# Brief: `--create-missing` for pos:import-history (inactive products for unmatched items)

Habib (2026-12-03): items in the file that match no POS product should be created as deactivated products instead of blocking the import.

Branch `claude/project-thread-ubfz4t` (fast-forwarded to latest master, which contains PR #95). Code in `larament/app/Services/HistoryImport/` + `ImportHistoryCommand`.

## Behaviour
- New option `--create-missing`. Without it, behaviour is unchanged (unmatched names block the import).
- Dry run with `--create-missing`: unmatched names are WARNINGS, not errors. Print the same table (name, line count, sales, 3 closest POS names) under a heading like «أصناف ستُنشأ غير مفعّلة» so typos can still be fixed via «مطابقة الأصناف» first. `unmatched-products.xlsx` is still written.
- Import with `--create-missing`: one product per unique NORMALISED name (same normalisation as ProductMatcher), created BEFORE the orders are written, then used for all matching lines.
- Product fields: `name` = the first spelling seen in the file; `is_active` false; `legacy` true; `type` = consumable; `unit` = the default unit the product create form uses (check ProductResource / factory; fall back to «قطعة» only if there is no default); `price` = the most frequent unit price for that name in the file (ties: latest order); `cost` = average of the file's cost column for that name if any, else 0; `barcode` = the barcode/code from the file only if exactly one distinct value was given for that name and no other product uses it, else null.
- Category: reuse a category named «أصناف النظام السابق», create it if missing (record whether this run created it).
- Create products with Eloquent (`Product::create`) so ProductObserver assigns product_ref, the inventory item (quantity 0), primary barcode and cost history. This is the ONE exception to direct inserts. Stock quantities must still not change. If a platform connection is active the product observer queues the product to sync_outbox; that is acceptable (catalog data, and the platform needs it before --push). Update the "sync_outbox unchanged" test: only `product` docs may be added, never orders/shifts/items/payments.
- Lines whose cost column is empty use the new product's cost; profit follows as today.
- Run log: add `created_product_ids` and `created_category_id`.
- Re-import: a later run must find products created by an earlier run through normal matching (inactive products already match), so no duplicates. Test this.
- Rollback: after deleting the run's shifts/orders, delete each created product ONLY if no order_items row references it any more (order_items.product_id is ON DELETE CASCADE, so deleting a used product would destroy other orders' lines; test this). Also delete its inventory_items/product_barcodes rows if not cascaded. Delete the category only if this run created it and it is now empty. Existing rules (newest run first, refused after --push) stay.
- Push: additionally call `BackfillService::queueCatalog()` before `queueRange()` so the platform has the products first.
- All console text and xlsx headers in Modern Standard Arabic (فصحى), no Egyptian dialect.

## Docs
Update `docs/dev/ops/history-import.md` (new option, product rollback rule) + a CHANGELOG line.

## Tests (tests/Feature/HistoryImport/)
- dry run with --create-missing: unmatched are warnings, nothing written.
- import creates exactly one inactive legacy consumable product per normalised name, in the legacy category, price = most frequent price, inventory quantity 0, no stock movements.
- two spellings that normalise the same give one product.
- without the flag: still blocked (existing test keeps passing).
- re-import does not duplicate products.
- rollback removes created products and the created category; rolling back run 2 then run 1 removes a product both runs used.
- push calls queueCatalog before queueRange.
