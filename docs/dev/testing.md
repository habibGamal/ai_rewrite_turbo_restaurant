# Testing & conventions

## Commands

| Task | Command (in `larament/`) |
|---|---|
| Quality gate | `composer review` (Pint → Pest → PHPStan) |
| Tests | `./vendor/bin/pest --parallel` |
| One file | `./vendor/bin/pest tests/Feature/SomeTest.php` |
| Static analysis | `./vendor/bin/phpstan analyse` (level 5, `app/` only) |
| Code style | `./vendor/bin/pint` |
| E2E | `bash e2e/stack.sh test` (from repo root; see [E2E stack](/dev/ops/e2e-stack)) |

Tests use in-memory SQLite (`phpunit.xml`). The base branch has about 80–86 known failing tests; judge a change by **no new failures**.

## Git workflow

- Work branches off `master` and PRs target `master`.
- Never run `php artisan serve` on a shared machine; the owner manages dev servers.

## Conventions

- Arabic UI strings: write Arabic directly or via `Wording::text()`. Never `__()` on Arabic text.
- New module screens: add to `ModuleScreens::map()` / `featureMap()` and use `BelongsToModule`.
- New module routes: add `module:<name>` middleware.
- Money changes that touch shifts: write audit rows with `AuditLogger`.
- Reports: use net sales (orders total minus refunds) and include returns.
- Domain side effects go in listeners on `App\Core\Events`, not in services.
- Filament 5: see `.claude/skills/filament-development/` for patterns (official skill plus `references/this-project.md`).

## E2E

Cross-system end-to-end tests live in `e2e/` and run the POS (`larament`) and website (`turbo_tenant`) together in Docker; see [End-to-end test stack](/dev/ops/e2e-stack) for full setup, fixtures, and control hooks.

- **Start, seed, and run (from repo root):**
  - `e2e/stack.sh up --reuse-host` (or `e2e/stack.sh install && e2e/stack.sh up`)
  - `e2e/stack.sh seed`
  - `e2e/stack.sh test` (or `E2E_AGENT=none e2e/stack.sh test tests/stack.e2e.ts` for exact checks without an agent model)
