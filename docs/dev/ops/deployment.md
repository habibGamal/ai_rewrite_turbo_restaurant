# Deployment

Production installs run on **Alpine Linux** with nginx + PHP-FPM 8.4 at `/var/www/turbo_restaurant/larament`.

## `deploy.sh`

`larament/deploy.sh` (also triggered remotely through `POST /api/management/deploy`) does, in order:

1. `git reset --hard && git pull` in `/var/www/turbo_restaurant`.
2. Installs `wkhtmltoimage` and the DejaVu / Droid fonts (Arabic receipts and barcode labels) if missing.
3. Upgrades PHP to 8.4 when needed and repoints PHP-FPM and nginx sockets. Makes sure the `sodium` extension (`php84-sodium`) is installed, which Passport needs for the AI assistant.
4. Adds the scheduler cron line.
5. Writes `APP_VERSION` from `git describe` and `PULSE_ENABLED=false` into `.env`. Laravel Pulse recording is paused in all shops; manual edits to `.env` are overwritten on the next update, so change `deploy.sh` to resume it.
6. `composer install`, `npm install && npm run build`.
7. Fixes ownership and permissions of `storage`, `bootstrap/cache`, `public`; `storage:link`.
8. `migrate --force`, `passport:keys` (only when `storage/oauth-private.key` is missing), `db:seed --class=RolesAndPermissionsSeeder --force`, `permission:cache-reset`, config/route/view cache, `optimize`.
9. Raises PHP and nginx upload limits (300 MB) and memory (1536 MB), sets larger FastCGI buffers, then `nginx -t && rc-service nginx reload`.
10. Switches time sync from `ntpd` (found crashed on shop VMs) to `chrony` (once).
11. Installs or updates **turbo-agent** with `scripts/install-turbo-agent.sh` (skipped when `MANAGE_OPERATIONS_URL` is not in `.env`; a failure never fails the deploy).

Each part prints a marker line `::step:: <key> <label>`. When manage_operations runs the update through turbo-agent, these markers become the step list on its live update page; run by hand they are plain output.

`refresh.sh` clears caches, rebuilds the frontend and restarts PHP-FPM and nginx without pulling.

## turbo-agent

turbo-agent is a small Go service (source in the `manage_operations` repository, `agent/`) that lets manage_operations update the POS live instead of calling `/api/management/deploy` through the Cloudflare tunnel, which timed out after about 100 seconds while `deploy.sh` kept running.

- `scripts/install-turbo-agent.sh` downloads the pinned version, checks its pinned SHA-256, installs `/usr/local/bin/turbo-agent` and the OpenRC service `turbo-agent` (runlevel `default`) and starts it. To ship a new agent version, change `AGENT_VERSION` and `AGENT_SHA256` there.
- On first start it reads `MANAGE_OPERATIONS_URL`, `APP_ID` and `MANAGEMENT_SECRET_KEY` from `.env` and enrolls itself with manage_operations; no code is typed on the VM.
- It only makes outbound HTTPS requests to manage_operations (status every 60 s, command check every 2 s) and runs only commands signed by manage_operations.
- Files: config `/etc/turbo-agent/config.json`, state `/var/lib/turbo-agent/`, log `/var/log/turbo-agent.log`. Check with `turbo-agent status` and `rc-service turbo-agent status`.
- When the agent runs an update it sets `TURBO_AGENT=1`; the install script then only replaces the binary, and the agent restarts itself after reporting the result.
- The old `/api/management/deploy` endpoint still works for shops without the agent.
- Since 0.2.0 the agent also runs the cloud backup when manage_operations turns it on: every 30 minutes it closes the MariaDB binary log (only `turbo_db`), sends it as a piece and keeps the server's receipt in `/var/lib/turbo-agent/backup-ledger.json`. Turning backup on writes `/etc/my.cnf.d/turbo-backup.cnf`; MariaDB is restarted to apply it during the next update (step `db_config`) or by the «إعادة تشغيل قاعدة البيانات لتفعيل النسخ» command. Local binary logs are deleted only 7 days after their receipt.
- Since 0.3.0 it also makes a full copy of `turbo_db` and of `storage/app` + `storage/logs/shifts` when backup starts and then every 7 days at 03:00, uploaded in resumable 8 MB chunks; manage_operations keeps the last 4 copies, a live shadow database and builds restore files for any moment in the last ~4 weeks. «استعادة إلى المتجر» in manage_operations replaces `turbo_db` on the shop (maintenance mode, a safety dump in `/var/lib/turbo-agent/restore-safety/` first, automatic rollback if the import fails).
- Since 0.4.0 (protocol v1.3 section 9.2) it listens on **`127.0.0.1:47200`** (loopback only, flag `--local-addr`) for the POS: `GET /local/v1/status` and `POST /local/v1/backup/{enable,disable,now,verify}` (body may carry `by`, the POS user name). Every call needs `Authorization: Bearer <key>`; the agent creates `/etc/turbo-agent/local.key` (root:nobody, `0640`) so PHP-FPM can read it. The vendor page «النسخ الاحتياطي السحابي» (feature `feature_cloud_backup_enabled`, `App\Services\CloudBackup\TurboAgentClient`) uses it; override with `TURBO_AGENT_URL`, `TURBO_AGENT_KEY_PATH`, `TURBO_AGENT_TIMEOUT` (`config/services.php` → `turbo_agent`). The POS never changes backup settings itself; restore is only from manage_operations.

## Nginx FastCGI buffers

Large response headers (for example the Inertia `/orders` page) made nginx answer **502 "upstream sent too big header"**. `deploy.sh` now adds these lines after `fastcgi_pass` in `/etc/nginx/http.d/localturbo.system.conf` (it deletes and re-adds them, so running it again is safe):

```nginx
fastcgi_buffer_size 32k;
fastcgi_buffers 16 32k;
fastcgi_busy_buffers_size 64k;
```

On a server with another vhost file name, add them by hand inside the `location ~ \.php$` block and reload nginx.

## Services to keep running

| Service | Command |
|---|---|
| Web | nginx + php-fpm84 |
| Queue worker | `php artisan queue:work` (restart with `queue:restart` after deploy) |
| WebSockets | `php artisan reverb:start` |
| Scheduler | cron `* * * * * php artisan schedule:run` (installed by deploy.sh) |

## New install checklist

<div class="steps">

1. Clone, create `.env` from `.env.example`, set `APP_KEY`, `APP_URL` (the public HTTPS address, needed by the AI assistant and label print links), `DB_*`, `BROADCAST_CONNECTION=reverb`, `REVERB_*`, `MANAGEMENT_SECRET_KEY`. Optional: `DB_AI_USERNAME` / `DB_AI_PASSWORD`, `MCP_REDIRECT_DOMAINS`, `PRINT_AGENT_WAIT_SECONDS`.
2. Run `deploy.sh`.
3. `php artisan pos:vendor`, log in as the vendor, run the setup wizard.
4. In Settings: shop name and logos, printer IP, receipt footer, scale prefix.
5. Change the seeded admin password; create cashier and kitchen users.
6. Optional: website link ([Website integration](/dev/website-integration#setup)), platform pairing ([Platform sync](/dev/platform-sync)), Turbo Label on shop PCs ([Printing](/dev/printing)), AI assistant ([AI assistant](/dev/ai-mcp#install-and-upgrade)).

</div>
