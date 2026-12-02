# Website ↔ POS fixes after the e2e suite

Status: implemented (2026-12-01): batches 1 and 3 merged (turbo_tenant #18, #19; POS #96), batch 4 merged (POS #97), batch 2 in turbo_tenant #20, batch 5 in turbo_tenant #21 + POS #99, e2e flips in POS #98. Planned 2026-11-30. This is the plan for the 7 bugs the e2e suite found (PRs #89–#92) and for the decisions taken in the grilling session that day. Decisions: ADR 0001–0003, `.workspace/do-it-later.md`, and the glossary. Every fix is done when its expected-fail e2e test turns green on the stack.

Repos: the POS is `larament` (PRs into `master`); the website is `turbo_tenant` (PRs into `refactoring`, plugin migrations run with `tenants:plugin:migrate`). Order = severity.

## Bugs

| # | Bug | Fix | Repo | Test that turns green |
| --- | --- | --- | --- | --- |
| 1 | Lost Paymob webhook is never recovered (order 168) | `PaymobService::inquire(order)` calls Paymob's transaction inquiry with the stored Paymob order id. It runs from a scheduled job (every 5 min, for online orders still pending after 10 min), from an admin action «تحقق من الدفع», and from the customer's return page. The result goes through the same path as a webhook, so an order is never paid twice. | website | Y8, R11 |
| 2 | Double submit creates two orders | Lock the cart row inside the order transaction, re-read it, and refuse an empty cart. The checkout sends an idempotency key, unique per tenant (migration); the same key twice returns the first order. The button is disabled while sending. | website | O8b |
| 3 | «Online payment off» only hides the option | `PlaceOrderRequest` rejects card/wallet when `online_payments_enabled` is off, with «الدفع الإلكتروني غير متاح حالياً». | website | Y11b |
| 4 | A POS return is never sent | The POS listens to `OrderReturned` and queues a return update (ADR 0002). The website gets the status «مرتجع» for a full return; a partial return keeps «مكتمل» and records the returned lines and amount. | POS + website | S9 |
| 5 | A wrong POS key is retried for 24 h | `POSApiClient` treats 401/403 as `PosDeliveryBlocked`: failed at once with «مفتاح الربط مع نقطة البيع غير صحيح». | website | A7b |
| 6 | Two coupon errors show in English | The coupon rule messages come from Laravel's Arabic language files, so the backend answers in Arabic itself. | website | P4c |
| 7 | The cart API drops item notes | Pass `notes` through to `CartService::addItem`. | website | I7b |

Example for #2: tabs A and B submit the same cart at once. A takes the lock and creates ORD-1; B waits, then finds the cart already checked out and gets ORD-1 back.

## Features decided in the grilling session

| Feature | Rule | Repo | ADR |
| --- | --- | --- | --- |
| Block unmapped products | They can't be added to the cart; checkout re-checks; the admin dashboard lists them. Message: «هذا المنتج غير متاح حالياً». | website | 0003 |
| POS → website sync queue | Status, totals, returns, prices and on/off go through a queue. It reads the current URL and token at every send, runs a connection test on save, and configuration errors pause it behind a banner. | POS | 0002 |
| POS owns the order after accept | Cash orders: total and line changes sync to the website. Card orders: accept or refuse only, no discounts or line edits. | POS + website | 0001 |
| Catalog push | The products-source POS pushes base price and active/inactive to every website product linked to the changed POS item. | POS + website | 0003 |
| Price gap alert | When `web_pos_diff` ≠ 0, show «فرق سعر بين الموقع ونقطة البيع» on the POS web-orders screen and on the website's price-sync page. | POS + website | 0003 |

Out of scope: the combo price split, item edits on card orders, and branch-network pricing (see `.workspace/do-it-later.md`).

## Batches

1. Website A: bugs 2 + 3.
2. Website B: bug 1 (the server needs the Laravel scheduler in cron).
3. Website C: bugs 5 + 6 + 7, plus blocking unmapped products.
4. POS: the sync queue (ADR 0002) and card-order restrictions (ADR 0001).
5. POS + website: returns (bug 4), the catalog push, and the price-gap alert, on top of batch 4.

Workflow: agy writes each batch; Claude reviews; the matching e2e tests must pass on the stack before merge, and the docs and CHANGELOG are updated in the same PR.
