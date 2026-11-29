# End-to-end test stack (POS + website)

`e2e/` holds a Docker stack that runs the POS and the website (`turbo_tenant`) side by side, links them the way a real branch is linked, and runs [e2e](https://e2e.com/docs) tests across both. Agent steps (`agent.act`, `agent.assert`) run on the Antigravity CLI (`agy`) over ACP.

## What runs

| Service | Image | Host URL | Notes |
| --- | --- | --- | --- |
| `db` | `mariadb:11.4` | `127.0.0.1:33306` (root / `e2e`) | Databases `pos_e2e`, `site_e2e`, and the tenant DB `tenante2e` |
| `pos` | `turbo-e2e-php:2` (PHP 8.4 Alpine) | `http://localhost:8001` | `admin@example.com` / `password`, web orders module on, day and shift open |
| `site` | same image | `http://e2e.localhost:8000` | Tenant `e2e` (E2eSeeder fixtures), customer `admin@example.com`, store admin `store-admin@example.com` (both `password`; with a tunnel the store admin password is random, see `e2e/.e2e/store-admin.env`) |
| `site-queue` | same image | | Sends website orders to the POS |
| `mailpit` | `axllent/mailpit` | `http://localhost:8025` | Catches every email from both apps |
| `tunnel` (opt-in) | `cloudflare/cloudflared` | printed by `stack.sh tunnel-url` | Public HTTPS URL for Paymob redirects and webhooks |
| `ngrok` (opt-in) | `ngrok/ngrok:3.39.13-alpine` | `https://$NGROK_DOMAIN` | Fixed-domain alternative to Cloudflare (`stack.sh up --ngrok`) |
| `runner` (opt-in) | Node 24 slim + Chromium headless shell | | For machines without Node/WSL and for CI |

Inside Docker the website reaches the POS at `http://pos:8000` (branch link and products repo), and the POS reaches the website at `http://e2e-shop.test:8000` (a network alias that is also a tenant domain), so status callbacks work without the tunnel.

## Two install modes

| Mode | Command | Downloads | Uses |
| --- | --- | --- | --- |
| Normal (default) | `e2e/stack.sh install` once, then `up` | about 1 to 1.3 GB the first time (about 10 minutes on a fast line) | `vendor/` and `node_modules` in container volumes; builds both front ends |
| Reuse host | `e2e/stack.sh up --reuse-host` | about 150 MB of images | The `vendor/` and `public/build` already in each repo on the host |

Both modes keep `bootstrap/cache` and `storage` in container volumes, so nothing in the host repos is changed except `public/build` when the normal install builds assets. The mode is remembered in `e2e/.e2e/mode`.

## Quick start

```bash
# Repos side by side: <dir>/ai_rewrite_turbo_restaurant and <dir>/turbo_tenant (else set SITE_DIR in e2e/.env.e2e)
e2e/stack.sh up --reuse-host      # or: e2e/stack.sh install && e2e/stack.sh up
e2e/stack.sh seed                 # fresh DBs, tenant, plugins, POS <-> website link
e2e/stack.sh test                 # needs Node 24 and agy for agent steps
E2E_AGENT=none e2e/stack.sh test tests/stack.e2e.ts   # exact checks only, no model
e2e/stack.sh restart              # after changing PHP code (opcache never re-reads files)
e2e/stack.sh down                 # keep data; `down --wipe` drops all volumes
```

On Windows, run `stack.sh` from Git Bash or WSL. Git Bash uses the Windows Node and the Windows `agy.exe` directly, so nothing has to be installed inside WSL.

The app code is bind-mounted from the host. On Docker Desktop each file read crosses into the host, so the PHP image turns opcache on for `artisan serve` and never re-checks files: the first request after a start takes 10 to 20 seconds, later ones about a second. `up` also deletes a `public/hot` file left by a Vite dev server that is no longer running, because it would make every page load blank.

`seed` runs `migrate:fresh` on both apps, then `e2e/seed/pos.php` and `e2e/seed/site.php`. It writes the merged fixture IDs and POS refs to `e2e/.e2e/seed.json`.

### Seed fixtures

| Type | Website fixture | POS ref | Notes |
| --- | --- | --- | --- |
| Products | `E2E Espresso` (15), `E2E Latte` (16) | `E2E-ESPRESSO`, `E2E-LATTE` | Base products in `E2E Espresso` category |
| Weighted product | `E2E Simple Coffee` (5) | `E2E-SIMPLE-COFFEE` | Weight options (`125 g` to `1 kg`), `Mid` and `سادة` variants |
| Variant product | `E2E Juice` (`Small`, `Large`) | `E2E-JUICE` (`Small` fallback), `E2E-JUICE-L` (`Large`) | `Small` uses product mapping; `E2E Extras` attached (`extra_option_id`) |
| Cheap product | `E2E Water` (`مياه اختبار`, 10 EGP) | `E2E-WATER` | Used to verify fixed-coupon floor-at-zero behaviour (`P2`) |
| Extras | `Extra milk` (15 EGP), `Gensing 1 g` (10 EGP) | `E2E-EXTRA-MILK`, unmapped | `Gensing 1 g` stays unmapped so it goes into POS line notes |
| Combo package | `E2E Combo` (200 EGP) | Exploded component refs | One `choose_one` group (`E2E Drink Choice`) with Espresso and Latte |
| Coupons | `E2E-PCT10`, `E2E-FIX20`, `E2E-CAT`, `E2E-OLD`, `E2E-USED`, `E2E-MIN500` | — | 10% all, 20 EGP all, 15% `E2E Espresso` category, expired, used-up (`1/1`), min 500 EGP |
| Branches & areas | `E2E Main Branch` (`E2E Downtown`, 20 EGP), `E2E Second Branch` (`E2E Nasr City`, 30 EGP) | Same POS (`http://pos:8000`) | Customer `admin@example.com` has a saved address in each area; `guest-checkout` plugin active |
| POS stock | `E2E-CUP` (consumable, qty 1000) | `E2E-CUP` | Keeps at least one stocked item so the POS day can open |

## Control hooks (`e2e/stack.sh ctl`)

`e2e/stack.sh ctl <action> [args...]` runs test-only hooks (`e2e/ctl/pos.php`, `e2e/ctl/site.php`). Every action refuses to run unless the POS DB is `pos_e2e` and the website central DB is `site_e2e` with tenant `e2e`. Each call prints one line of JSON on stdout and exits non-zero with `{"error":"..."}` on failure.

| Action | Side | What it does |
| --- | --- | --- |
| `pos-down` / `pos-up` | POS | Stops or starts the `pos` container; `pos-up` waits for `/up` |
| `pos-maintenance-on` / `pos-maintenance-off` | POS | Enables (`503`) or disables Laravel maintenance mode on `pos` |
| `queue-down` / `queue-up` | Website | Stops or starts the `site-queue` worker container |
| `site-down` / `site-up` | Website | Stops or starts the `site` container; `site-up` waits for `/up` |
| `pos-reverb-unreachable` / `pos-reverb-restore` | POS | Recreates `pos` with `BROADCAST_CONNECTION=reverb` pointed at an unreachable port, or restores `log` |
| `shift-close [--settle]` / `shift-open` | POS | Ends (optionally settling leftover open orders first) or starts the POS shift using `ShiftService` |
| `day-close` / `day-open` | POS | Closes or opens the POS day using `InventoryDailyAggregationService` |
| `can-accept-order` | POS | Reports `WebApiService::canAcceptOrder()`, `getShiftId()`, shift/day status, and `DailySnapshot` presence |
| `daily-snapshot <on\|off>` | POS | Creates or deletes today's `DailySnapshot` row on `pos` |
| `pos-integration-token [token\|restore]` | POS | Reads or updates `website_integration_token` on POS settings |
| `product-deactivate <ref>` / `product-activate <ref>` | POS | Toggles `is_active` by `product_ref` |
| `product-price <ref> <price>` | POS | Sets POS product `price` by `product_ref` |
| `pos-product-create <ref> <name> <price> [type]` | POS | Creates or updates a POS product (`manufactured`, `consumable`, `raw_material`) |
| `pos-product-delete <ref>` | POS | Deletes a POS product by `product_ref` |
| `pos-discount <pos_order_id> <amount> [percent\|value]` | POS | Applies an order discount on POS via `WebApiService::applyDiscount` |
| `pos-edit-items <pos_order_id> <ref> <qty>` | POS | Appends an item line on a POS order via `OrderService::updateOrderItems` |
| `pos-return <pos_order_id>` | POS | Processes a full POS return via `OrderReturnService::processReturn` |
| `last-web-order` | POS | Returns the newest POS web order (header, customer, lines) |
| `web-order <order_number_or_key>` | POS | Returns a specific POS web order by `order_number` or `web_order_key` |
| `web-order-count <order_number_or_key>` | POS | Returns how many POS web orders match that number or key |
| `status <pos_order_id> <status>` | POS | Moves a POS web order (`processing`, `out_for_delivery`, `completed`, `cancelled`) and notifies the website |
| `order <order_number>` | Website | Returns order totals, branch/customer snapshot, `status_events`, `order_pos_deliveries` row, attempts (with `trigger`), and `idempotency_key` |
| `last-order` | Website | Same output for the newest website order |
| `guest-order <order_number> [phone]` | Website | Returns a guest website order and `guest_user` record (verifies guest status and optional phone) |
| `branch-key <branch_id> [api_key\|restore]` | Website | Gets or sets `pos_api_key` on a tenant branch |
| `set-mapping <product_id> <pos_ref> [branch_id]` | Website | Upserts a `ProductPosMapping` row (general or branch-specific) |
| `clear-mapping <product_id> [branch_id]` | Website | Deletes `ProductPosMapping` rows for a product (general or branch-specific) |
| `find-new-products` | Website | Runs `PosCatalogDiff::findNewProducts()` against POS |
| `import-products <pos_id_csv>` | Website | Runs `PosProductImporter::importProducts()` for comma-separated POS IDs |
| `delete-imported-product <pos_ref>` | Website | Deletes a non-core imported website product and its `ProductPosMapping` |
| `reset-order-sync <order_number>` | Website | Resets website order to `pending` and delivery to `failed` for catch-up resend checks |
| `site-setting <key> [value]` | Website | Gets or sets a whitelisted tenant setting (`work_times` accepts JSON, `all-closed`, or `clear`; plus `accept_orders_after_work_times`, `cod_fee`, `online_payments_enabled`, `simplified_address_enabled`) |
| `catalog-diff` | Website | Runs `PosCatalogDiff::findProductsWithPriceChanges()` and returns differing items |
| `retry-due [order_number]` | Website | Sets `available_at` to now on delayed `SendOrderToPosJob` rows for tenant `e2e` and waits up to 60 s for queue processing |
| `pos-payload <order_number>` | Website | Prints the exact POS URL, headers, and payload built by `OrderPOSPayloadBuilder` |
| `resend <order_number>` | Website | Calls admin manual resend (`OrderDeliveryDispatcher::request`) and waits for queue completion |
| `meta-contents <order_number>` | Website | Computes `OrderPurchaseContents::fromOrder` JSON without calling Meta |
| `webhook-replay <order_number> [--bad-hmac\|--refunded\|--failed]` | Website | Replays or builds a Paymob webhook POST to `/api/webhooks/paymob` (`{"skipped":"no paymob keys"}` if unconfigured) |
| `callback-url <order_number> [--failed]` | Website | Builds a Paymob redirect callback URL path (`/orders/{id}/payment/callback?...`) signed with `PaymobService::buildHmacStringForCallback` |
| `payment-events <order_number>` | Website | Lists `payment_events` rows (`merchant_order_id`) and current `payment_status` |
| `refund-order <order_number>` | Website | Marks a completed order `refunded` via `PaymentStateMachine` and returns `OrderDeliveryEligibility` status |
| `cancel-order <order_number>` | Website | Marks a website order `cancelled` and returns `OrderDeliveryEligibility` status |
| `delivery-eligibility <order_number>` | Website | Checks `OrderDeliveryEligibility::isEligible()` and `blockingReason()` |
| `payment-recovery-check <order_number>` | Website | Runs `schedule:run` and lists payment artisan commands, scheduled tasks, and `PaymobService` methods |
| `branch-columns` | Website | Lists columns of the tenant `branches` table |
| `token` | Website | Prints the website integration token for `/api/order-status` |

## Paymob test payments and the tunnel

1. Put the Paymob **test** credentials in `e2e/.env.e2e` (`E2E_PAYMOB_SECRET_KEY`, `E2E_PAYMOB_PUBLIC_KEY`, `E2E_PAYMOB_INTEGRATION_IDS`, `E2E_PAYMOB_HMAC_SECRET`, plus the test card fields). The file is git-ignored.
2. `e2e/stack.sh up --tunnel` (or `--ngrok`) then `e2e/stack.sh seed`. Seeding adds the tunnel host as a tenant domain and switches online payment on in test mode.
3. Open the storefront through the tunnel URL (`SITE_PUBLIC_URL` in `e2e/.e2e/urls.env`). The website builds Paymob's `redirection_url` and `notification_url` from the request host (`OrderPaymentDispatcher`), and `X-Forwarded-Proto: https` from the tunnel makes them HTTPS, so Paymob's webhook reaches `/api/webhooks/paymob`.

Without `CLOUDFLARE_TUNNEL_TOKEN` the stack opens a free quick tunnel with a new `*.trycloudflare.com` address on every start; rerun `seed` after restarting it. For a fixed address, create a tunnel in Cloudflare Zero Trust that routes your hostname to `http://site:8000`, and set `CLOUDFLARE_TUNNEL_TOKEN`, `E2E_TUNNEL_HOSTNAME` and `E2E_TUNNEL_COMMAND="tunnel --no-autoupdate run"`.

### Using ngrok instead of Cloudflare

1. Set `NGROK_AUTHTOKEN` and `NGROK_DOMAIN` (your reserved ngrok domain) in `e2e/.env.e2e`.
2. Start the stack with `e2e/stack.sh up --ngrok` (it refuses to start if either variable is empty).
3. Run `e2e/stack.sh seed`. This adds `NGROK_DOMAIN` to the `e2e` tenant domains and writes `SITE_PUBLIC_URL=https://$NGROK_DOMAIN` to `e2e/.e2e/urls.env`.
4. To run the hosted Paymob card entry test (`Y2`, skipped by default), keep the ngrok tunnel up (`up --ngrok` + `seed`) and run:

```bash
E2E_PAYMOB_CARD_TESTS=1 e2e/stack.sh test tests/payments.e2e.ts --headed
```

When finished with public Paymob testing, stop the tunnel (`e2e/stack.sh down && e2e/stack.sh up` without `--ngrok`) and re-run `e2e/stack.sh seed`.

Pages opened through a tunnel travel over the internet; everything else stays on the machine. All ports (`8000`, `8001`, `8025`, `33306`) listen on `127.0.0.1` only.

While a tunnel runs, the test store is public. So the website debug pages are off by default and `up` switches them on only when no tunnel is asked for or still running; and `seed` gives `store-admin@example.com` a random password, saved in `e2e/.e2e/store-admin.env`. The seeded customer `admin@example.com` / `password` still works through the tunnel, so stop the tunnel when you are done with Paymob tests (`stack.sh down`, then `stack.sh up` without the flag).

## Agent steps on agy

`e2e/e2e.config.ts` uses the generic `acp()` executor from `@e2e-dev/acp` (not in the e2e docs yet; the docs show only Claude Code and Codex):

```ts
acp({ command: 'agy', args: ['acp', '--process-per-session'], model: process.env.E2E_AGY_MODEL })
```

- `--process-per-session` is needed because e2e gives the agent its step tools through an HTTP MCP server.
- `E2E_AGY_MODEL` must be a model id that `agy acp` offers; a wrong value fails with the list. Over ACP the ids have no effort suffix (`gemini-4-hydrogen`, `gemini-3.8-flash`, `claude-sonnet-4-6`, …), unlike `agy models` (`gemini-4-hydrogen-high`), and `agy acp` has no `--effort` flag, so the effort level cannot be chosen. Other extra agy flags go in `E2E_AGY_ARGS`.
- `@e2e-dev/acp` 0.1.4 does not recognise agy's tool calls, so `npm install` runs `e2e/scripts/patch-acp-agy.mjs` (postinstall, and again on every `stack.sh test`). It teaches the executor two things: agy names a step-tool call `mcp_e2e_step_<tool>`, and agy saves screenshots and long results of step tools as files in its own session folder (`~/.gemini/antigravity-cli/brain/<session>/.system_generated/steps/<n>/media_<m>.png` or `output.txt`) and reads them back. Only reads of exactly those files are allowed; any other agy tool still fails the step. Remove the script once `@e2e-dev/acp` handles agy.
- Sign in once with `agy acp --login` (or an interactive `agy` session). agy must be installed where the tests run, so agent tests run from the host or WSL, not in the `runner` container.
- e2e gives the agent only its step tools. If agy calls its own file, shell or web tools, the step fails.
- Passed `agent.act` steps are cached in `e2e/.e2e/cache` and replay without calling agy.

## Tests

| File | What it checks | Needs a model |
| --- | --- | --- |
| `tests/stack.e2e.ts` | POS accepts the shared API key and rejects a wrong one; storefront shows the e2e menu | no |
| `tests/regression.e2e.ts` | Regression checks R1–R12 across POS and website via API + `stack.sh ctl` | no |
| `tests/orders.e2e.ts` | Phase 2 order types, guest/new-address checkout, branch routing, store hours, concurrency (O1–O8) | no |
| `tests/items.e2e.ts` | Phase 2 item mappings, variants, weights, extras, notes, combos, bilingual names (I1–I10) | no |
| `tests/pricing.e2e.ts` | Phase 2 coupons, COD/delivery fees, cashier discount, POS price drift (P1–P7) | no |
| `tests/availability.e2e.ts` | Phase 3 POS availability, retries, 401/409/503, queue worker, closed shift/day (A1–A12) | no |
| `tests/mapping.e2e.ts` | Phase 3 product mappings, unmapped/inactive/branch refs, POS product importer (M1–M7) | no |
| `tests/status-sync.e2e.ts` | Phase 3 POS → website status sync, error rollback, returns gap, catch-up resend (S1–S10) | no |
| `tests/payments.e2e.ts` | Phase 4 Paymob online payments via ngrok, COD completion, webhooks, refunds, offline fallback (Y1–Y11) | `Y2` only (`E2E_PAYMOB_CARD_TESTS=1`) |
| `tests/web-order-to-pos.e2e.ts` | Customer orders on the website, cashier accepts on the POS, website shows the order in preparation | yes (agy) |

### Regression suite (`tests/regression.e2e.ts`)

| Test | What it checks | Requires |
| --- | --- | --- |
| `R1` | Website order reaches POS with `X-Api-Key`; missing or wrong key returns 401 | Seeded stack |
| `R2` | `/api/order-status` rejects missing/wrong bearer token (401) and accepts `ctl token` (200) | Seeded stack, `ctl token` |
| `R3` | Mapped (`Large` → `E2E-JUICE-L`) and unmapped (`Small` → `E2E-JUICE`) variants keep `النوع` in POS notes | Seeded `E2E Juice` variants |
| `R4` | Takeaway order transitions `processing` → `completed` on POS and website without 409 | `ctl status` |
| `R5` | Re-POSTing exact POS payload returns `already_received: true`; manual resend keeps POS count at 1 | `ctl pos-payload`, `ctl pos-down`/`up`, `ctl resend` |
| `R6` | POS stores web order and website marks it `sent` even when Reverb is unreachable | `ctl pos-reverb-unreachable` / `restore` |
| `R7` | Weighted coffee (0.250 × 2) maps `Extra milk` to `E2E-EXTRA-MILK` (qty 2, `إضافة على: ...`) and puts `Gensing 1 g` in notes | Seeded product 5 + extras |
| `R7b` | Normal variant item (`E2E Juice` Large, qty 2) maps `Extra milk` to `E2E-EXTRA-MILK` (qty 2, `إضافة على: عصير اختبار`) and keeps `النوع` note | Seeded `E2E Juice` + `E2E Extras` |
| `R8` | COD delivery order transitions through `out_for_delivery` to `completed` on website and marks `payment_status` `completed` | `ctl status` |
| `R9` | Weighted item counts as quantity 1 (`num_items = 1`) in `OrderPurchaseContents::fromOrder` | `ctl meta-contents` |
| `R10` | Tenant `branches` table includes `pos_api_key` and website orders send to POS | `ctl branch-columns` |
| `R11` | Lost Paymob webhook leaves paid order unrecovered (`PaymobService.php`, `PaymentCallbackService.php:19-32`, `ViewOrder.php:31-67`, `routes/console.php:14`) | Expected fail (`ctl callback-url`, `payment-recovery-check`) |
| `R12` | POS down walks 5 quick tries + 5 long retry rounds (`1h, 2h, 4h, 8h, 9h`) to `EXHAUSTED_REASON`, and recovers cleanly when POS returns | `ctl pos-down`/`up`, `ctl retry-due` |

### Orders suite (`tests/orders.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `O1` | Signed-in delivery with saved address sends `web_delivery`, Arabic address (`عمارة` / `الدور` / `شقة`), delivery fee in POS `service`, and matching total | Pass |
| `O2` | Signed-in takeaway sends `web_takeaway` with 0 delivery/service fee and no delivery address | Pass |
| `O3` | Guest delivery creates guest order, verifies `/api/guest-checkout/track`, sends guest name/phone/address and delivery fee to POS | Pass |
| `O4` | Guest takeaway sends `web_takeaway` with 0 fee and guest phone on POS customer | Pass |
| `O5` | First order with a new address saves address via `/api/locations-delivery/addresses` and forwards formatted Arabic address to POS | Pass |
| `O6` | Area served by `E2E Second Branch` (`E2E Nasr City`, 30 EGP) routes website order and delivery attempt to second branch and POS | Pass |
| `O7` | Closed `work_times` blocks placement (`422`) when `accept_orders_after_work_times=false` and accepts orders when `true` (`ctl site-setting`) | Pass |
| `O8` | Two concurrent `/api/orders/place` submits never duplicate a POS order for the same website order (`web-order-count === 1` per website order) | Pass |
| `O8b` | Double submit of one cart should create at most one website order (`PlaceOrderService.php:36-55` reads cart outside `OrderRepository.php:73` transaction/cart lock, so both race and create 2 orders) | Expected fail |

### Items suite (`tests/items.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `I1` | Simple mapped product (`espresso` × 3) creates one `E2E-ESPRESSO` POS line with qty 3, POS price 166, total 498 | Pass |
| `I2` | Variant with own mapping (`E2E Juice` Large) sends `E2E-JUICE-L` and note `النوع: كبير` | Pass |
| `I3` | Variant without own mapping (`E2E Juice` Small) falls back to `E2E-JUICE` and note `النوع: صغير` | Pass |
| `I4` | Weighted coffee (`0.125`, `0.250`, `1.000` kg) sends exact kg quantities to POS while Meta `OrderPurchaseContents` counts each as `1` | Pass |
| `I5` | Mapped extra (`Extra milk` × 2 on `E2E Juice` Large × 2) creates `E2E-EXTRA-MILK` line with qty 4 and note `إضافة على: عصير اختبار` | Pass |
| `I6` | Unmapped extra (`Gensing 1 g`) stays in main line `اضافات` notes while POS total still matches website total | Pass |
| `I7` | Arabic customer order `note` reaches POS `order_notes` and website/POS totals match | Pass |
| `I7b` | Cart API `notes` on regular `'product'` line (`StoreCartItemRequest.php:28` accepts `notes`, but `CartEngineApiController.php:55-63` / `CartService::addItem` `CartService.php:73-94` never pass it; API gap, storefront does not send regular item notes today) | Expected fail |
| `I8` | Combo package (`E2E Combo`, 200 EGP) explodes selected component (`E2E-ESPRESSO`, POS line 166 + `web_pos_diff` 34 = total match) | Recorded open |
| `I9` | Mixed cart keeps variant, weight, mapped/unmapped extras, combo, and order `note` together | Pass |
| `I10` | Bilingual product (`E2E Juice` / `عصير اختبار`) sends `name_ar` first in POS payload notes while POS displays its own product name (`عصير اختبار كبير`) | Pass |

### Pricing suite (`tests/pricing.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `P1` | Percentage coupon (`E2E-PCT10`, 10% off 332 EGP = 33.20) matches POS discount and total | Pass |
| `P2` | Fixed coupon (`E2E-FIX20`, 20 EGP) matches POS discount and floors below-20 cart (`E2E Water`, 10 EGP) at `0` | Pass |
| `P3` | Category coupon (`E2E-CAT`, 15% off `E2E Espresso` only) discounts Espresso (24.90) without discounting Juice Small | Pass |
| `P4` | Expired (`E2E-OLD`), used-up (`E2E-USED`), and below-minimum (`E2E-MIN500`) coupons return `422` without creating orders | Pass |
| `P4b` | Expired coupon (`E2E-OLD`) displays localized Arabic error (`انتهت صلاحية هذا الكوبون.`) in `[data-testid="coupon-error-message"]` at `/checkout` | Pass |
| `P4c` | Used-up (`E2E-USED`) and below-minimum (`E2E-MIN500`) coupons display raw English in `/checkout` (`MaxUsageCouponRule.php:15` vs `validationErrors.ts:23` key mismatch; `MinOrderTotalCouponRule.php:20` has no map entry in `validationErrors.ts:21-24`) | Expected fail |
| `P5` | `E2E-PCT10` + 20 EGP delivery + 12 EGP `cod_fee` yields website total 181.40 and POS `service = 32` with matching total | Pass |
| `P6` | Cashier applies 30 EGP discount via `ctl pos-discount` (`186` → `156`); website order stays `186` with `discount = 0` today | Recorded open |
| `P7` | Changing `E2E-ESPRESSO` to 199 on POS appears in `ctl catalog-diff`, POS keeps line price `199`, website total `186` wins, and `web_pos_diff = -33` | Pass |

### Phase 2 exposed bugs (expected-fail)

- **`O8b`** (`PlaceOrderService.php:36-55`, `OrderRepository.php:73-114`): Double submit of one cart creates two separate website orders because `getLines()` runs outside the database transaction/lock before `clearCart()`.
- **`I7b`** (`CartEngineApiController.php:55-63`, `CartService.php:73-94`): Regular `'product'` cart lines drop `notes` on `POST /api/cart/items` even though `StoreCartItemRequest.php:28` validates `notes` and `OrderRepository.php:157` / `POSProductResolver.php:263` support it (API-only gap today).
- **`P4c`** (`MaxUsageCouponRule.php:15`, `MinOrderTotalCouponRule.php:20`, `validationErrors.ts:21-24`): Storefront checkout leaves used-up and minimum-order coupon errors in English because `MaxUsageCouponRule` wording differs from `ARABIC_ERROR_MAP` and the minimum-order message has no entry.

### Availability suite (`tests/availability.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `A1` | POS up and shift open sends immediately in one `sent` attempt with matching total | Pass |
| `A2` | POS stopped runs 5 quick tries (`3s`) and schedules round 1 (`~3600s`) in `retry_wait` | Pass |
| `A3` | POS returning during retry round delivers once via `retry-due` | Pass |
| `A4` | POS returning `503` (`pos-maintenance-on`) retries with identical `idempotency_key` and delivers once on recovery | Pass |
| `A5` | POS times out after storing order (`POSApiClient.php:21` 30s timeout; no `tc` in `pos` container and no deterministic post-commit stall hook without modifying read-only POS code) | Skip |
| `A6` | Closed shift and closed day make `can-accept-order` return `false`, holding deliveries in `retry_wait` (`deferred`) until reopened | Pass |
| `A6b` | Removed: `canAcceptOrder()` also accepts when a `DailySnapshot` row exists for today (`WebApiService.php:58-60`), but nothing in the POS writes that table any more, so this path cannot happen in practice (dead code, not a live bug). `ctl daily-snapshot` is kept to check it by hand. | — |
| `A7` | Wrong branch `pos_api_key` prevents delivery (`web-order-count === 0`) and recovers cleanly via `retry-due` once key is restored | Pass |
| `A7b` | HTTP `401` on `/api/can-accept-order` throws `PosBranchUnreachable` (`POSApiClient.php:74-75`) causing a 5-attempt retry storm instead of failing permanently on attempt 1 | Expected fail |
| `A8` | Direct POS replay with altered content gets HTTP `409`; website delivery marks `pos_status = 'failed'` in 1 attempt without retrying | Pass |
| `A9` | Admin `ctl resend` delivers immediately with the same `idempotency_key` and logs a `manual` attempt | Pass |
| `A10` | Unreachable POS Reverb leaves delivery and status `sent` unaffected (`ctl pos-reverb-unreachable` / `restore`) | Pass |
| `A11` | Orders created while `site-queue` is stopped stay `queued` (`0` attempts) and send when `queue-up` runs | Pass |
| `A12` | Batch of 5 orders queued while POS is down all arrive once in order (`web-order-count === 1` each) after `pos-up` + `retry-due` | Pass |

### Mapping suite (`tests/mapping.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `M1` | Fully mapped multi-item order (`espresso`, `juice Large`) sends expected POS refs with matching total | Pass |
| `M2` | Unmapped product (`water` without mapping): solo order fails POS `422` (`validation.required`); mixed order omits unmapped line without substituting a wrong product (`web_pos_diff = 10`) | Recorded open |
| `M3` | Nonexistent `pos_item_id` (`E2E-MISSING-REF-999`) fails permanently in 1 attempt with missing-product Arabic reason | Pass |
| `M4` | Inactive POS product (`product-deactivate E2E-WATER`) is still accepted by POS today (`WebApiService::fillOrderItems` does not filter `is_active`) | Pass |
| `M5` | Branch-specific `ProductPosMapping` overrides general mapping for orders routed to `E2E Second Branch` | Pass |
| `M6` | `PosProductImporter::importProducts()` imports a new POS product, creates category/mapping, and clears it from `findNewProducts()` | Pass |
| `M7` | Non-sellable POS type (`raw_material`) is excluded from `PosCatalogDiff::findNewProducts()` and not imported | Pass |

### Status sync suite (`tests/status-sync.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `S1` | POS accept sets website `status = 'processing'` and renders `قيد المعالجة` badge + `قيد التحضير` timeline on `/orders/:id` | Pass |
| `S2` | POS `out_for_delivery` updates website status and badge (`خارج للتوصيل`) | Pass |
| `S3` | Completing COD delivery order marks website `completed` and `payment_status = 'completed'` | Pass |
| `S4` | Takeaway order completes directly from `processing` without `409` | Pass |
| `S5` | POS cancel (`rejectOrder`) transitions website order to `cancelled` | Pass |
| `S6` | Editing items via `OrderService::updateOrderItems` (`ctl pos-edit-items`) updates POS totals while website order stays unchanged today | Recorded open |
| `S7` | Wrong POS `website_integration_token` gets HTTP `401` and rolls back POS status to `pending` inside transaction | Pass |
| `S8` | Stopped `site` container causes callback failure and POS rollback (`pending`); website catches up only when cashier retries after `site-up` | Pass |
| `S9` | POS return via `OrderReturnService::processReturn()` completes locally without notifying website (`OrderReturnService.php:132`, `WebApiService.php:544`, `OrderStatusController.php:39`) | Expected fail |
| `S10` | `ctl resend` after POS advanced status gets `already_received: true` and `OrderPOSService::catchUpStatus()` steps website through `pending → processing → out_for_delivery` | Pass |

### Phase 3 exposed bugs (expected-fail & skips)

- *(not a live bug)* `WebApiService.php:58-60` checks `DailySnapshot`, which nothing in the POS writes any more; the fallback is dead code. No test.
- **`A7b`** (`POSApiClient.php:74-75`, `SendOrderToPosJob.php:82,115-124`): HTTP `401` on `/api/can-accept-order` throws `PosBranchUnreachable`, triggering 5 quick tries and a 24h retry schedule instead of failing immediately.
- **`S9`** (`OrderReturnService.php:132`, `WebApiService.php:544`, `OrderStatusController.php:39`): Processing a return on the POS fires an internal `OrderReturned` event with no listener or website API webhook/status, leaving the website order `completed`.
- **`A5`** *(skipped)* (`POSApiClient.php:21`, `SendOrderToPosJob.php:45`): `tc` is absent from `turbo-e2e-php:2`, and pausing single-process `artisan serve` right between the POS DB commit and HTTP response flush cannot be done deterministically without modifying read-only POS code.

### Payments suite (`tests/payments.e2e.ts`)

| Test | What it checks | Result |
| --- | --- | --- |
| `Y1` | COD order sends to POS immediately (`1` attempt) and sets `payment_status = 'completed'` when POS marks order `completed` | Pass |
| `Y2` | Hosted Paymob card checkout completes via test card, webhook marks order paid, POS receives once, callback shows success (`E2E_PAYMOB_CARD_TESTS=1` only) | Skip unless `E2E_PAYMOB_CARD_TESTS=1` |
| `Y3` | Declined Paymob card leaves order unpaid and unsent (`19-paymob-sandbox.live.spec.ts` / `docs/dev/integrations/paymob.md` document no declined test card values) | Skip |
| `Y4` | Abandoning hosted Paymob checkout keeps order `pending`, POS `not_ready`, `web-order-count = 0`, and cleared cart rejects accidental retry (`422`) | Pass |
| `Y5` | Signed redirect before webhook renders pending (`?status=pending`, `is_paid = false`), then webhook marks order `completed` and sends once (`web-order-count = 1`) | Pass |
| `Y6` | Replaying Paymob webhook twice transitions once, records `1` `payment_events` row, and sends to POS once | Pass |
| `Y7` | Webhook with bad HMAC returns HTTP `400` (`Invalid webhook signature`) and leaves order `pending` and `not_ready` | Pass |
| `Y8` (`R11`) | Lost webhook order with signed success redirect stays `pending` after `schedule:run`; no Paymob inquiry or recovery command exists | Expected fail |
| `Y9` | Paid order while POS is down retains `payment_status = 'completed'`, follows `retry_wait` quick tries, and delivers once on `pos-up` + `retry-due` | Pass |
| `Y10` | Refunded (`PaymentStateMachine` → `refunded`) and cancelled orders are blocked by `OrderDeliveryEligibility::blockingReason()`, never reach POS, and refuse manual resend | Pass |
| `Y11` | Disabling `online_payments_enabled` hides `[data-testid="payment-online-radio"]` on `/checkout` while keeping COD | Pass |
| `Y11b` | `POST /api/orders/place` accepts `payment_method = 'card'` even when `online_payments_enabled = false` (`PlaceOrderRequest.php:47`, `OrderManagementPlugin.php:28-33`, `PaymentProcessingPlugin.php:14-17`) | Expected fail |

### Phase 4 exposed bugs (expected-fail & skips)

- **`Y8` / `R11`** (`PaymobService.php`, `PaymentCallbackService.php:19-32`, `ViewOrder.php:31-67`, `routes/console.php:14`): No Paymob transaction inquiry, scheduled reconciliation job, or admin verification action recovers an order whose server-to-server webhook was lost; `/orders/{id}/payment/callback` only reads database state.
- **`Y11b`** (`PaymentProcessingBootstrapContributor.php:28`, `PlaceOrderRequest.php:47`, `OrderManagementPlugin.php:28-33`, `PaymentProcessingPlugin.php:14-17`): Switching off `online_payments_enabled` hides the card option in the UI, but `POST /api/orders/place` still accepts `payment_method = 'card'` and creates a Paymob intention.
- **`Y2`** *(skipped unless `E2E_PAYMOB_CARD_TESTS=1`)*: Card-entry checkout on Paymob's hosted page runs only when the owner sets `E2E_PAYMOB_CARD_TESTS=1` (headed run with ngrok tunnel up).
- **`Y3`** *(skipped)*: Neither repository documents declined Paymob test card values.

The website repo keeps its own Playwright suite in `tests/e2e`; it targets the same `http://e2e.localhost:8000` tenant, so `npm run test:e2e` there works against this stack after `seed`.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `vendor/ is missing` in container logs | Normal mode: run `stack.sh install`. Reuse mode: run `composer install` in that repo on the host |
| Storefront loads without styles | `public/build` is missing: run `npm run build` in the website repo, or `stack.sh install` |
| Website order stays unsent | `stack.sh logs site-queue`; check the branch link is `http://pos:8000` and the POS day is open (`stack.sh seed`) |
| Paymob webhook never arrives | The order was placed on `e2e.localhost`, not on the tunnel URL; place it through `SITE_PUBLIC_URL` |
| TLS errors while building behind a proxy that re-signs TLS | Copy the proxy CA to `e2e/docker/php/certs/<name>.crt` and rebuild |
