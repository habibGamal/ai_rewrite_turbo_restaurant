# Operations runbooks

Operational recovery and maintenance procedures for production POS installs.

## Rebuilding order lines lost to a product delete

Before the product delete guard, `order_items.product_id` cascaded on delete: deleting a product wiped every historical line that sold it. The order header (`sub_total`, `total`, `profit`) survived, so the order kept its money but showed no lines, and the platform rejected it or showed lower product sales.

`orders:rebuild-lost-items` (`RebuildLostOrderItemsCommand` over `App\Services\Repairs\LostOrderItemsRebuildService`) rebuilds those lines from the shift log files in `storage/logs/shifts/shift_<id>_<date>.log`. Preview first, then apply and resend the period to the platform:

```bash
php artisan orders:rebuild-lost-items --from=2026-08-01 --to=2026-11-30
php artisan orders:rebuild-lost-items --from=2026-08-01 --to=2026-11-30 --apply
```

On CloudPanel servers run it as the site user (`sudo -u <site-user> php artisan ...`).

How it works:

- **Candidates:** non-cancelled orders whose `sub_total` is more than 0.05 above the sum of their remaining lines.
- **Replay:** reads each candidate's item changes («حفظ تعديلات الطلب») from its shift's log and replays `added`, `quantity_changed` and `removed` to get the final quantity per product. A line is rebuilt only for a product id that no longer exists in `products`.
- **Price:** the logged `unit_price` when present (logs since 2026-11-18). Otherwise, an order with one lost product takes `(sub_total − remaining lines) ÷ quantity`; an order with several uses the price learned from orders where that product was the only lost one, and solves at most one unknown. The rebuilt lines always add up to the stored `sub_total`.
- **Cost:** `total − tax − profit − equipment_cost − cost of remaining lines`, split over the rebuilt lines by value, so the stored profit stays correct.
- **Products:** each deleted product is recreated with its old id, its logged name, the latest derived price and cost, type manufactured, **inactive**, in the category «أصناف محذوفة مستعادة».
- **Unresolved:** orders with no log entries, a product logged without an id, or prices that don't add up are listed with a reason and left untouched.
- **Safety:** the preview changes nothing, and each run saves the full plan to the `local` disk at `repairs/lost-order-items/<timestamp>.json`. Applying runs in one transaction, never changes the order header or stock, and is idempotent. New lines and products queue platform documents through the usual outbox observers; still resend the period from «ربط المنصة» → «إعادة إرسال فترة».

Stock movements and purchase or waste lines of the deleted product are not rebuilt.

## Historical shift date recovery

On MariaDB with implicit `TIMESTAMP` defaults enabled, the original `shifts.start_at` column could acquire `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`. Updating UUIDs or `business_date` on historical shifts then overwrote `start_at`, and the backfill copied that overwritten date to the platform. See [Platform sync](/dev/platform-sync) for how shift documents are synced.

Migration `2026_10_31_235959_preserve_shift_start_at` removes `ON UPDATE` while keeping existing values. Its rollback keeps the safe definition. To repair shifts whose `start_at` was already overwritten, preview first on the POS:

```bash
php artisan migrate --force
php artisan platform:repair-shift-dates
```

Verify from the table that historical `created_at` matches the real shift opening time, then apply and sync:

```bash
php artisan platform:repair-shift-dates --apply --from-created-at
php artisan platform:sync --max-seconds=120
```

How `platform:repair-shift-dates` (`RepairShiftDatesCommand`) works:

- **Candidate selection:** selects closed shifts where `DATE(start_at) > DATE(end_at)` and `created_at <= end_at`, plus open shifts where `DATE(created_at) < DATE(start_at)` and orders exist with `orders.created_at >= shifts.created_at` and `DATE(orders.created_at) < DATE(shifts.start_at)`. Normal shifts and valid post-midnight shifts are left untouched.
- **Backup before write:** saves the original shift rows under the `local` disk at `repairs/shift-dates/<uuid>.json` before modifying any row; aborts if writing the backup fails.
- **Transactional repair and requeue:** restores `start_at` and `business_date` from `created_at` in one transaction, queues new outbox rows for the shift and its orders, returns and expenses, and when paired queues `day_summary` for both the old and corrected dates. Repeat runs are idempotent.
- **Platform workers:** keep the platform ingest/aggregate workers and scheduler running so higher document versions update the warehouse rows and mark both old and corrected business dates dirty.
