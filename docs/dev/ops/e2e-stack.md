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
| Extras | `Extra milk` (15 EGP), `Gensing 1 g` (10 EGP) | `E2E-EXTRA-MILK`, unmapped | `Gensing 1 g` stays unmapped so it goes into POS line notes |
| Combo package | `E2E Combo` (200 EGP) | Exploded component refs | One `choose_one` group (`E2E Drink Choice`) with Espresso and Latte |
| Coupons | `E2E-PCT10`, `E2E-FIX20`, `E2E-CAT`, `E2E-OLD` | — | 10% all, 20 EGP all, 15% `E2E Espresso` category, expired |
| Branches & areas | `E2E Main Branch` (`E2E Downtown`, 20 EGP), `E2E Second Branch` (`E2E Nasr City`, 30 EGP) | Same POS (`http://pos:8000`) | Customer `admin@example.com` has a saved address in each area |
| POS stock | `E2E-CUP` (consumable, qty 1000) | `E2E-CUP` | Keeps at least one stocked item so the POS day can open |

## Control hooks (`e2e/stack.sh ctl`)

`e2e/stack.sh ctl <action> [args...]` runs test-only hooks (`e2e/ctl/pos.php`, `e2e/ctl/site.php`). Every action refuses to run unless the POS DB is `pos_e2e` and the website central DB is `site_e2e` with tenant `e2e`. Each call prints one line of JSON on stdout and exits non-zero with `{"error":"..."}` on failure.

| Action | Side | What it does |
| --- | --- | --- |
| `pos-down` / `pos-up` | POS | Stops or starts the `pos` container; `pos-up` waits for `/up` |
| `pos-reverb-unreachable` / `pos-reverb-restore` | POS | Recreates `pos` with `BROADCAST_CONNECTION=reverb` pointed at an unreachable port, or restores `log` |
| `shift-close` / `shift-open` | POS | Ends or starts the POS shift using `ShiftService` |
| `day-close` / `day-open` | POS | Closes or opens the POS day using `InventoryDailyAggregationService` |
| `product-deactivate <ref>` / `product-activate <ref>` | POS | Toggles `is_active` by `product_ref` |
| `last-web-order` | POS | Returns the newest POS web order (header, customer, lines) |
| `web-order <order_number_or_key>` | POS | Returns a specific POS web order by `order_number` or `web_order_key` |
| `web-order-count <order_number_or_key>` | POS | Returns how many POS web orders match that number or key |
| `status <pos_order_id> <status>` | POS | Moves a POS web order (`processing`, `out_for_delivery`, `completed`, `cancelled`) and notifies the website |
| `order <order_number>` | Website | Returns order totals, `order_pos_deliveries` row, attempts, and `idempotency_key` |
| `last-order` | Website | Same output for the newest website order |
| `retry-due [order_number]` | Website | Sets `available_at` to now on delayed `SendOrderToPosJob` rows for tenant `e2e` and waits up to 60 s for queue processing |
| `pos-payload <order_number>` | Website | Prints the exact POS URL, headers, and payload built by `OrderPOSPayloadBuilder` |
| `resend <order_number>` | Website | Calls admin manual resend (`OrderDeliveryDispatcher::request`) and waits for queue completion |
| `meta-contents <order_number>` | Website | Computes `OrderPurchaseContents::fromOrder` JSON without calling Meta |
| `webhook-replay <order_number> [--bad-hmac]` | Website | Replays or builds a Paymob webhook POST to `/api/webhooks/paymob` (`{"skipped":"no paymob keys"}` if unconfigured) |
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
| `R11` | Paid order lost its webhook (skipped: Phase 4 Paymob flow through ngrok required; no recovery command exists) | Phase 4 / ngrok |
| `R12` | POS down walks 5 quick tries + 5 long retry rounds (`1h, 2h, 4h, 8h, 9h`) to `EXHAUSTED_REASON`, and recovers cleanly when POS returns | `ctl pos-down`/`up`, `ctl retry-due` |

The website repo keeps its own Playwright suite in `tests/e2e`; it targets the same `http://e2e.localhost:8000` tenant, so `npm run test:e2e` there works against this stack after `seed`.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| `vendor/ is missing` in container logs | Normal mode: run `stack.sh install`. Reuse mode: run `composer install` in that repo on the host |
| Storefront loads without styles | `public/build` is missing: run `npm run build` in the website repo, or `stack.sh install` |
| Website order stays unsent | `stack.sh logs site-queue`; check the branch link is `http://pos:8000` and the POS day is open (`stack.sh seed`) |
| Paymob webhook never arrives | The order was placed on `e2e.localhost`, not on the tunnel URL; place it through `SITE_PUBLIC_URL` |
| TLS errors while building behind a proxy that re-signs TLS | Copy the proxy CA to `e2e/docker/php/certs/<name>.crt` and rebuild |
