#!/usr/bin/env bash
# POS + website end-to-end test stack.
#
#   e2e/stack.sh install            # normal mode: composer + npm inside containers (first time, on WiFi)
#   e2e/stack.sh up [--reuse-host] [--tunnel] [--ngrok]
#   e2e/stack.sh seed               # fresh databases, links POS <-> website, Paymob test keys, writes .e2e/seed.json
#   e2e/stack.sh test [e2e args]    # runs the e2e tests from this machine (Node 24 / WSL)
#   e2e/stack.sh test --docker      # runs them in the slim runner container instead
#   e2e/stack.sh restart            # after changing PHP code (opcache does not re-read files)
#   e2e/stack.sh tunnel-url | logs [service] | down [--wipe] | status
#   e2e/stack.sh ctl <action> [args...]   # test-only control hooks (prints one line of JSON)
#
# ctl actions (POS):
#   pos-down | pos-up                           # stop or start the POS container (waits for /up)
#   pos-maintenance-on | pos-maintenance-off    # put POS into 503 maintenance mode or bring back up
#   queue-down | queue-up                       # stop or start the website site-queue worker
#   site-down | site-up                         # stop or start the website container (waits for /up)
#   pos-reverb-unreachable | pos-reverb-restore # recreate POS with unreachable Reverb or restore default log driver
#   shift-close | shift-open                    # close or open the POS shift via ShiftService
#   day-close | day-open                        # close or open the POS day via InventoryDailyAggregationService
#   can-accept-order                            # check POS canAcceptOrder, getShiftId, shift/day/snapshot state
#   daily-snapshot <on|off>                     # create or remove today's DailySnapshot row on POS
#   pos-integration-token [token|restore]       # read or set POS website_integration_token
#   website-sync | website-sync-run [--probe] | website-sync-resume  # POS website sync queue state, send now (re-test if paused), resume as after saving settings
#   product-deactivate <ref>                    # set is_active=false by POS product_ref
#   product-activate <ref>                      # set is_active=true by POS product_ref
#   product-price <ref> <price>                 # update POS product price by product_ref
#   pos-product-create <ref> <name> <price> [type] # create/update POS product (manufactured|consumable|raw_material)
#   pos-product-delete <ref>                    # delete POS product by product_ref
#   pos-discount <pos_order_id> <amt> [type]    # apply POS discount on web order (type: value|percent)
#   pos-edit-items <pos_order_id> <ref> <qty>   # append POS order item via OrderService::updateOrderItems
#   pos-return <pos_order_id>                   # process full POS return on completed web order
#   last-web-order                              # newest POS web order JSON (header, customer, lines)
#   web-order <order_number_or_key>             # specific POS web order JSON by order_number or web_order_key
#   web-order-count <order_number_or_key>       # count of POS web orders matching order_number or web_order_key
#   status <pos_order_id> <status>              # transition POS web order (processing|out_for_delivery|completed|cancelled)
#
# ctl actions (Website):
#   order <order_number>                        # website order JSON (totals, delivery row, attempts, idempotency_key)
#   last-order                                  # newest website order JSON
#   guest-order <order_number> [phone]          # website guest order JSON + guest_user details
#   branch-key <branch_id> [api_key|restore]    # get or set branch pos_api_key
#   set-mapping <product_id> <pos_ref> [branch] # upsert ProductPosMapping
#   clear-mapping <product_id> [branch]         # delete ProductPosMapping for product (and optional branch)
#   find-new-products                           # PosCatalogDiff::findNewProducts JSON
#   import-products <pos_id_csv>                # run PosProductImporter::importProducts for POS IDs
#   delete-imported-product <pos_ref>           # remove imported non-core website product and mapping by pos_ref
#   reset-order-sync <order_number>             # set order back to pending + delivery failed for S10 catch-up test
#   site-setting <key> [value]                  # get/set tenant setting (work_times|accept_orders_after_work_times|cod_fee|online_payments_enabled|simplified_address_enabled)
#   catalog-diff                                # PosCatalogDiff::findProductsWithPriceChanges JSON
#   retry-due [order_number]                    # make delayed SendOrderToPosJob(s) due now and wait for queue pickup
#   pos-payload <order_number>                  # exact URL, headers, and POS payload built by OrderPOSPayloadBuilder
#   resend <order_number>                       # run admin manual resend (OrderDeliveryDispatcher::request) and wait
#   meta-contents <order_number>                # Meta Purchase contents JSON (OrderPurchaseContents::fromOrder)
#   webhook-replay <order_number> [--bad-hmac|--refunded|--failed]  # POST Paymob webhook payload (or {"skipped":"no paymob keys"})
#   callback-url <order_number> [--failed]      # build signed Paymob redirect callback URL path + HMAC
#   payment-events <order_number>               # list PaymentEvent rows and current payment_status for order
#   refund-order <order_number>                 # mark paid order refunded via PaymentStateMachine
#   cancel-order <order_number>                 # mark order cancelled via Order model
#   delivery-eligibility <order_number>         # inspect OrderDeliveryEligibility::blockingReason for order
#   payment-recovery-check <order_number>       # run schedule:run + inspect Paymob/artisan payment recovery capabilities
#   branch-columns                              # list columns of the tenant branches table
#   token                                       # print the website integration token for /api/order-status
#
# --reuse-host mounts the vendor/ (and built assets) you already have on the host, so
# nothing is downloaded except the small PHP/MariaDB/Mailpit images. The choice is
# remembered in e2e/.e2e/mode until you pass the other flag.
set -euo pipefail
# Git Bash on Windows rewrites arguments that look like Unix paths (/e2e-seed/pos.php becomes
# C:/Program Files/Git/e2e-seed/pos.php) before docker sees them. Turn that off.
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

E2E_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$E2E_DIR"
mkdir -p .e2e

ENV_FILE="$E2E_DIR/.env.e2e"
[ -f "$ENV_FILE" ] || cp "$E2E_DIR/.env.e2e.example" "$ENV_FILE"
set -a
# shellcheck disable=SC1090
. "$ENV_FILE"
set +a

: "${SITE_PORT:=8000}" "${POS_PORT:=8001}"
: "${E2E_WEB_API_KEY:=193b6c8a03c1e8d097b8b942ded69113448c1239c66c47ba}"
: "${E2E_INTEGRATION_TOKEN:=6f116e325584c28f9df277036fec3b9567db489bfc9e28f7}"
export SITE_PORT POS_PORT E2E_WEB_API_KEY E2E_INTEGRATION_TOKEN

log() { printf '\033[1;36m[e2e]\033[0m %s\n' "$*"; }
die() { printf '\033[1;31m[e2e]\033[0m %s\n' "$*" >&2; exit 1; }

mode() { cat .e2e/mode 2>/dev/null || echo full; }
set_mode_from_args() {
  for a in "$@"; do
    case "$a" in
      --reuse-host) echo reuse-host > .e2e/mode ;;
      --full) echo full > .e2e/mode ;;
    esac
  done
}

compose() {
  local files=(-f compose.yml)
  [ "$(mode)" = full ] && files+=(-f compose.full.yml)
  docker compose --env-file .env.e2e "${files[@]}" "$@"
}

tunnel_running() {
  compose --profile tunnel --profile ngrok ps --status running --services 2>/dev/null | grep -qxE 'tunnel|ngrok'
}

has_flag() { local f="$1"; shift; for a in "$@"; do [ "$a" = "$f" ] && return 0; done; return 1; }

strip_url_scheme() {
  local val="$1"
  val="${val#https://}"
  val="${val#http://}"
  val="${val%/}"
  printf '%s' "$val"
}

cmd_install() {
  echo full > .e2e/mode
  log "Building the PHP image"
  compose build pos
  log "composer install (POS + website) into container volumes"
  compose --profile install run --rm install-php \
    "cd /app/pos/larament && composer install --no-interaction --no-progress --no-scripts --ignore-platform-req=php \
     && cd /app/site && composer install --no-interaction --no-progress --no-scripts --ignore-platform-req=php"
  if has_flag --skip-assets "$@"; then
    log "Skipping front-end build (--skip-assets): using the public/build already in each repo"
  else
    log "npm ci + build (POS + website); writes each repo's public/build"
    compose --profile install run --rm install-assets \
      "cd /app/pos/larament && npm ci --no-audit --no-fund && npm run build \
       && cd /app/site && npm ci --no-audit --no-fund && npm run build"
  fi
  log "Install done. Next: e2e/stack.sh up && e2e/stack.sh seed"
}

cmd_up() {
  set_mode_from_args "$@"
  if [ "$(mode)" = reuse-host ]; then
    [ -f "${POS_DIR:-..}/larament/vendor/autoload.php" ] || die "POS vendor/ missing on the host. Run composer install there, or use: stack.sh install"
    [ -f "${SITE_DIR:-../../turbo_tenant}/vendor/autoload.php" ] || die "Website vendor/ missing on the host (SITE_DIR=${SITE_DIR:-../../turbo_tenant})"
  fi
  drop_stale_hot_file "${POS_DIR:-..}/larament/public/hot"
  drop_stale_hot_file "${SITE_DIR:-../../turbo_tenant}/public/hot"
  local services=(db mailpit pos site site-queue)
  local profiles=()
  # A tunnel puts the website on the public internet: no debug pages (they show env values).
  # Debug is off by default (compose.yml) and only switched on when no tunnel is asked for
  # and none is still running from an earlier `up --tunnel` / `up --ngrok`.
  if has_flag --tunnel "$@" || has_flag --ngrok "$@" || tunnel_running; then
    export E2E_SITE_DEBUG=false
  else
    export E2E_SITE_DEBUG=true
  fi
  if has_flag --tunnel "$@"; then
    profiles+=(--profile tunnel)
    services+=(tunnel)
  fi
  if has_flag --ngrok "$@"; then
    [ -n "${NGROK_AUTHTOKEN:-}" ] || die "NGROK_AUTHTOKEN must be set in e2e/.env.e2e to use --ngrok"
    [ -n "${NGROK_DOMAIN:-}" ] || die "NGROK_DOMAIN must be set in e2e/.env.e2e to use --ngrok"
    profiles+=(--profile ngrok)
    services+=(ngrok)
  fi
  log "Starting stack in $(mode) mode"
  compose "${profiles[@]}" up -d "${services[@]}"
  wait_http "http://localhost:${POS_PORT}/up" POS
  wait_http "http://localhost:${SITE_PORT}/up" Website
  log "POS:     http://localhost:${POS_PORT}  (admin@example.com / password)"
  log "Website: http://e2e.localhost:${SITE_PORT}"
  log "Mailpit: http://localhost:${MAILPIT_PORT:-8025}"
  if has_flag --tunnel "$@"; then
    log "Tunnel:  $(tunnel_url || echo 'starting... run: e2e/stack.sh tunnel-url')"
  fi
  if has_flag --ngrok "$@"; then
    log "Ngrok:   https://$(strip_url_scheme "${NGROK_DOMAIN}")"
  fi
}

# A public/hot file left behind by a Vite dev server that is no longer running makes every
# page ask that dead server for its JS and CSS, so the apps render blank. Vite writes the file
# again when the dev server starts, so removing a stale one is safe.
drop_stale_hot_file() {
  local hot="$1" url
  [ -f "$hot" ] || return 0
  url="$(tr -d '\r\n' < "$hot")"
  if curl -fsS --noproxy '*' --max-time 2 "$url/@vite/client" >/dev/null 2>&1; then
    log "Vite dev server at $url is running; pages load assets from it ($hot)"
  else
    rm -f "$hot"
    log "Removed stale $hot (no Vite dev server at $url)"
  fi
}

wait_http() {
  local url="$1" name="$2"
  for _ in $(seq 1 180); do
    curl -fsS --noproxy '*' "$url" >/dev/null 2>&1 && return 0
    sleep 2
  done
  die "$name did not answer at $url. See: e2e/stack.sh logs"
}

tunnel_url() {
  if [ -n "${E2E_TUNNEL_HOSTNAME:-}" ]; then echo "https://${E2E_TUNNEL_HOSTNAME}"; return 0; fi
  local url=""
  for _ in $(seq 1 30); do
    url="$(compose --profile tunnel logs tunnel 2>/dev/null | grep -oE 'https://[a-z0-9-]+\.trycloudflare\.com' | tail -1 || true)"
    [ -n "$url" ] && { echo "$url"; return 0; }
    sleep 2
  done
  return 1
}

site_artisan() { compose exec -T site php artisan "$@"; }
pos_artisan() { compose exec -T pos php artisan "$@"; }

cmd_seed() {
  local domains="e2e.localhost,e2e-shop.test"
  local tunnel=""
  local ngrok_url=""
  if compose --profile tunnel ps --status running --services 2>/dev/null | grep -qx tunnel; then
    tunnel="$(tunnel_url || true)"
    [ -n "$tunnel" ] && domains="$domains,${tunnel#https://}"
  fi
  if compose --profile ngrok ps --status running --services 2>/dev/null | grep -qx ngrok; then
    local ngrok_host
    ngrok_host="$(strip_url_scheme "${NGROK_DOMAIN:-}")"
    if [ -n "$ngrok_host" ]; then
      domains="$domains,$ngrok_host"
      ngrok_url="https://$ngrok_host"
    fi
  fi

  log "POS: fresh database"
  pos_artisan migrate:fresh --seed --force
  local pos_seed_out pos_seed_json
  pos_seed_out="$(compose exec -T \
    -e E2E_WEB_API_KEY -e E2E_INTEGRATION_TOKEN \
    -e E2E_WEBSITE_URL="http://e2e-shop.test:8000" \
    pos php /e2e-seed/pos.php)"
  printf '%s\n' "$pos_seed_out"
  pos_seed_json="$(printf '%s\n' "$pos_seed_out" | tail -n 1 | tr -d '\r')"

  log "Website: fresh central + tenant databases"
  compose exec -T db mariadb -uroot -pe2e -e "DROP DATABASE IF EXISTS tenante2e"
  site_artisan migrate:fresh --seed --force
  site_artisan plugin:discover
  site_artisan app:create-tenant --id=e2e --domain=e2e.localhost
  for p in catalog-products locations-delivery cart-engine order-management payment-processing \
           guest-checkout coupons-promotions combo-packages customer-favorites product-reviews \
           hero-banners cms-pages pos-integration; do
    site_artisan tenant:plugin:activate e2e "$p"
  done
  site_artisan tenants:plugin:migrate --force || true
  compose exec -T -e E2E_INTEGRATION_TOKEN site php artisan tenants:seed --tenants=e2e --class='Database\Seeders\E2eSeeder' --force
  local site_seed_out site_seed_json
  site_seed_out="$(compose exec -T \
    -e E2E_WEB_API_KEY -e E2E_TENANT_DOMAINS="$domains" -e E2E_POS_URL="http://pos:8000" \
    -e E2E_PAYMOB_SECRET_KEY -e E2E_PAYMOB_PUBLIC_KEY -e E2E_PAYMOB_INTEGRATION_IDS -e E2E_PAYMOB_HMAC_SECRET \
    site php /e2e-seed/site.php)"
  printf '%s\n' "$site_seed_out"
  site_seed_json="$(printf '%s\n' "$site_seed_out" | tail -n 1 | tr -d '\r')"

  # Merge both seed JSON lines into e2e/.e2e/seed.json so tests can read all IDs from one file.
  compose exec -T site php -r '
    $pos = json_decode($argv[1], true);
    $site = json_decode($argv[2], true);
    if (! is_array($pos) || ! is_array($site)) {
        fwrite(STDERR, "Failed to merge seed JSON outputs\n");
        exit(1);
    }
    echo json_encode(["pos" => $pos, "site" => $site], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
  ' "$pos_seed_json" "$site_seed_json" > .e2e/seed.json

  local public_url="${ngrok_url:-$tunnel}"

  # Store admin for tests that need /admin. With a public tunnel the store is on the internet,
  # so the admin gets a random password, saved only in e2e/.e2e/store-admin.env.
  local admin_password="password"
  if [ -n "$public_url" ]; then
    admin_password="$(od -An -N18 -tx1 /dev/urandom | tr -d ' \n')"
  fi
  printf 'STORE_ADMIN_EMAIL=store-admin@example.com\nSTORE_ADMIN_PASSWORD=%s\n' "$admin_password" > .e2e/store-admin.env
  site_artisan tinker --execute="tenancy()->initialize('e2e'); App\\Models\\User::updateOrCreate(['email'=>'store-admin@example.com'],['name'=>'E2E Store Admin','password'=>'${admin_password}','email_verified_at'=>now(),'is_admin'=>true]);" >/dev/null

  {
    echo "SITE_URL=http://e2e.localhost:${SITE_PORT}"
    echo "POS_URL=http://localhost:${POS_PORT}"
    [ -n "$public_url" ] && echo "SITE_PUBLIC_URL=$public_url"
  } > .e2e/urls.env
  log "Seeded. URLs written to e2e/.e2e/urls.env; fixtures written to e2e/.e2e/seed.json"
  [ -n "$public_url" ] && log "Paymob callbacks reach: $public_url/api/webhooks/paymob"
  [ -z "${E2E_PAYMOB_SECRET_KEY:-}" ] && log "No Paymob test keys in e2e/.env.e2e, so online payment stays off."
  return 0
}

run_ctl_php() {
  local service="$1" script="$2"; shift 2
  local out err_file rc=0
  err_file="$(mktemp)"
  out="$(compose exec -T -e E2E_WEB_API_KEY="$E2E_WEB_API_KEY" -e E2E_INTEGRATION_TOKEN="$E2E_INTEGRATION_TOKEN" "$service" php "$script" "$@" 2>"$err_file")" || rc=$?
  if [ -s "$err_file" ]; then
    cat "$err_file" >&2
  fi
  rm -f "$err_file"
  if [ -n "$out" ]; then
    printf '%s\n' "$out" | tail -n 1 | tr -d '\r'
  elif [ "$rc" -ne 0 ]; then
    printf '{"error":"ctl command failed (exit %d)"}\n' "$rc"
  fi
  return "$rc"
}

wait_service_up() {
  local url="$1" name="$2"
  for _ in $(seq 1 90); do
    if curl -fsS --noproxy '*' "$url" >/dev/null 2>&1; then
      return 0
    fi
    sleep 1
  done
  printf '{"error":"%s did not answer at %s"}\n' "$name" "$url"
  return 1
}

wait_pos_up() {
  wait_service_up "http://localhost:${POS_PORT}/up" POS
}

cmd_ctl() {
  local action="${1:-}"
  if [ -z "$action" ]; then
    printf '{"error":"missing ctl action"}\n'
    return 1
  fi
  shift

  case "$action" in
    pos-down)
      if ! compose stop pos >&2; then
        printf '{"error":"failed to stop pos container"}\n'
        return 1
      fi
      printf '{"pos_up":false}\n'
      ;;
    pos-up)
      if ! compose start pos >&2; then
        printf '{"error":"failed to start pos container"}\n'
        return 1
      fi
      wait_pos_up || return 1
      printf '{"pos_up":true}\n'
      ;;
    pos-maintenance-on)
      if ! compose exec -T pos php artisan down --status=503 >/dev/null 2>&1; then
        printf '{"error":"failed to enable POS maintenance mode"}\n'
        return 1
      fi
      printf '{"pos_maintenance":true}\n'
      ;;
    pos-maintenance-off)
      if ! compose exec -T pos php artisan up >/dev/null 2>&1; then
        printf '{"error":"failed to disable POS maintenance mode"}\n'
        return 1
      fi
      printf '{"pos_maintenance":false}\n'
      ;;
    queue-down)
      if ! compose stop site-queue >&2; then
        printf '{"error":"failed to stop site-queue container"}\n'
        return 1
      fi
      printf '{"queue_up":false}\n'
      ;;
    queue-up)
      if ! compose start site-queue >&2; then
        printf '{"error":"failed to start site-queue container"}\n'
        return 1
      fi
      printf '{"queue_up":true}\n'
      ;;
    site-down)
      if ! compose stop site >&2; then
        printf '{"error":"failed to stop site container"}\n'
        return 1
      fi
      printf '{"site_up":false}\n'
      ;;
    site-up)
      if ! compose start site >&2; then
        printf '{"error":"failed to start site container"}\n'
        return 1
      fi
      wait_service_up "http://localhost:${SITE_PORT}/up" Website || return 1
      printf '{"site_up":true}\n'
      ;;
    pos-reverb-unreachable)
      if ! E2E_POS_BROADCAST_CONNECTION=reverb E2E_POS_REVERB_HOST=127.0.0.1 E2E_POS_REVERB_PORT=19999 compose up -d pos >&2; then
        printf '{"error":"failed to recreate pos container with unreachable reverb"}\n'
        return 1
      fi
      wait_pos_up || return 1
      printf '{"broadcast_connection":"reverb","reverb_host":"127.0.0.1","reverb_port":19999}\n'
      ;;
    pos-reverb-restore)
      if ! E2E_POS_BROADCAST_CONNECTION=log compose up -d pos >&2; then
        printf '{"error":"failed to restore pos container broadcast connection"}\n'
        return 1
      fi
      wait_pos_up || return 1
      printf '{"broadcast_connection":"log"}\n'
      ;;
    website-sync|website-sync-run|website-sync-resume|shift-close|shift-open|day-close|day-open|can-accept-order|daily-snapshot|pos-integration-token|product-deactivate|product-activate|product-price|pos-product-create|pos-product-delete|pos-discount|pos-edit-items|pos-return|last-web-order|web-order|web-order-count|status)
      run_ctl_php pos /e2e-ctl/pos.php "$action" "$@"
      ;;
    order|last-order|product|guest-order|branch-key|set-mapping|clear-mapping|find-new-products|import-products|delete-imported-product|reset-order-sync|site-setting|catalog-diff|retry-due|pos-payload|resend|meta-contents|webhook-replay|callback-url|payment-events|refund-order|cancel-order|delivery-eligibility|payment-recovery-check|branch-columns|token|paymob-webhook|backdate-order|reconcile-payments)
      run_ctl_php site /e2e-ctl/site.php "$action" "$@"
      ;;
    *)
      printf '{"error":"unknown ctl action: %s"}\n' "$action"
      return 1
      ;;
  esac
}

cmd_test() {
  if has_flag --docker "$@"; then
    local rest=()
    for a in "$@"; do [ "$a" = --docker ] || rest+=("$a"); done
    compose --profile runner run --rm --build runner run "${rest[@]}"
    return
  fi
  command -v node >/dev/null || die "Node 24 is needed (inside WSL on Windows), or use: stack.sh test --docker"
  [ -d node_modules ] || { log "Installing e2e packages (~95 MB, once)"; npm install --no-audit --no-fund; }
  node scripts/patch-acp-agy.mjs >/dev/null
  drop_stale_hot_file "${POS_DIR:-..}/larament/public/hot"
  drop_stale_hot_file "${SITE_DIR:-../../turbo_tenant}/public/hot"
  [ -f .e2e/urls.env ] && { set -a; . .e2e/urls.env; set +a; }
  npx e2e run "$@"
}

case "${1:-help}" in
  install) shift; cmd_install "$@" ;;
  up) shift; cmd_up "$@" ;;
  seed) shift; cmd_seed "$@" ;;
  ctl) shift; cmd_ctl "$@" ;;
  test) shift; cmd_test "$@" ;;
  tunnel-url) tunnel_url || die "No tunnel URL yet. Is the stack up with --tunnel?" ;;
  logs) shift; compose --profile tunnel --profile ngrok logs -f --tail=100 "$@" ;;
  restart) compose restart pos site site-queue; wait_http "http://localhost:${POS_PORT}/up" POS; wait_http "http://localhost:${SITE_PORT}/up" Website ;;
  status) compose --profile tunnel --profile ngrok ps; echo "mode: $(mode)" ;;
  down)
    shift
    if has_flag --wipe "$@"; then compose --profile tunnel --profile ngrok --profile runner down -v; else compose --profile tunnel --profile ngrok --profile runner down; fi ;;
  *) sed -n '2,32p' "$0" ;;
esac
