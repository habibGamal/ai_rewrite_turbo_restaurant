# AGENTS.md

## Project Overview

Turbo POS rewrites **turbo_resturant** (legacy AdonisJS, **read-only reference**) into **larament** (multi-purpose modular POS for restaurants, cafés, bakeries, fashion, grocery, and retail).

- `larament/` — Primary app: Laravel 11 (`^11.9`), FilamentPHP v5 (`~5.0`), React 18 + Inertia 2 + Ant Design 5 + TypeScript + Tailwind v4, Pest 4, PHPStan level 5.
- `label-agent/` — Turbo Label (.NET 8 Windows tray print app for barcode labels and hosted receipts).
- `docs/` — VitePress site: Arabic user guide at `/` and English developer handbook at `docs/dev/`.
- `.workspace/` — Agent drafts, specs, issue tickets, glossary, ADRs, coding standards, research, and handoffs.
- `manage_operations/` — Optional gitignored ops/deploy repo if present locally (check its own `composer.json`/`package.json`).

**Defaults:** `APP_LOCALE=ar` · Currency `EGP` · Timezone `Africa/Cairo` · Seeded admin `admin@example.com` / `password`.

## Read Before Exploring

Check the handbook before grepping `larament/` to avoid wasted exploration:

- **Code layout, screens, URLs & middleware** → `docs/dev/architecture.md`
- **Business types, modules, `OptionalFeature` flags, `Wording::text()`** → `docs/dev/modules.md`
- **Order types, `OrderBehaviorRegistry`, domain events (`Core/Events`)** → `docs/dev/orders-and-events.md`
- **Shifts, expected cash formula, returns, deferred payment** → `docs/dev/money.md`
- **Printing, Reverb/queues, settings, permissions, MCP, branches/sync, ops** → `docs/dev/index.md`
- **FilamentPHP admin resources & Livewire/Pest tests** → `.claude/skills/filamentphp-planning/` and `.claude/skills/filamentphp-testing/` *(metadata targets 4.x; `larament/` uses `~5.0`, verify v5 differences against `larament/vendor/filament/`)*
- **Remote MCP server / Passport OAuth** → `.claude/skills/laravel-mcp-server/SKILL.md` *(read `references/this-project.md` first)*

## Architecture (`larament/`)

- **Modular monolith (`app/Modules/`)**: `Restaurant`, `Delivery`, `WebOrders`, `ExternalSellers`, `Manufacturing`, `Retail` (each with a `ModuleServiceProvider`, routes, listeners, Filament screens), plus `Module`, `BusinessType`, `ModuleScreens`, `Wording`.
- **Core & Orders**: `app/Core/` (domain events, broadcast listeners, `AuditLogger`, order extensions), `app/Orders/` (`OrderBehaviorRegistry`, `OrderTypeCatalog`, behaviours, tabs, tenders), `app/Costing/`, `app/Sync/`, `app/Broadcasting/`.
- **Application layers**: `app/Services/`, `app/Repositories/`, `app/DTOs/`, `app/Enums/`, `app/Helpers.php` (autoloaded).
- **Admin (`app/Filament/`)**: Resources, pages, widgets, actions (module-owned screens live under `app/Modules/<Module>/Filament/`).
- **Frontend (`resources/js/`)**: Entry `app.tsx`, `Pages/`, `Components/` (`@/*` alias in `tsconfig.json`).
- **Database**: Local MySQL (`larament/.env.example` uses `3306`; some setups use `8085`); tests run on SQLite in-memory (`phpunit.xml`).

## Commands

Run `larament/` commands from `larament/` (`cd larament && <cmd>`):

| Task | Command |
|---|---|
| Quality gate (Pint → Pest → PHPStan) | `composer review` |
| Format PHP (Pint; auto-runs via `.claude/hooks/pint.js`) | `./vendor/bin/pint` |
| Run tests (Pest, parallel, SQLite in-memory) | `./vendor/bin/pest --parallel` |
| Single test file | `./vendor/bin/pest tests/Feature/SomeTest.php` |
| Static analysis (PHPStan level 5, `app/` only) | `./vendor/bin/phpstan analyse` |
| Build frontend (TypeScript + Vite) | `npm run build` |
| E2E tests (POS + website stack, from repo root; see `docs/dev/ops/e2e-stack.md`) | `bash e2e/stack.sh test` |
| Check docs & `.md` allow-list (from repo root) | `bash scripts/docs-check.sh` *(add `--build` for full + public VitePress builds)* |

- **Known test baseline:** the base branch has ~80–86 known failing Pest tests (`docs/dev/testing.md`); judge changes by **no new failures**.
- **Dev server rule:** **Never run `php artisan serve`** (including via `composer dev`, which invokes it) — the user manages dev servers.
- **Claude Code cloud sessions:** if `larament/vendor/` is missing (e.g. fresh checkout), run `bash larament/scripts/cloud-setup.sh` (~30s; prefetches locked commits around proxy zip blocks), then `cd larament && php vendor/bin/pest --parallel`. The `.claude/hooks/session-start.js` hook runs this automatically on session start.

## Git, Docs & Workspace Rules

- PRs target `master`.
- Any PR changing behaviour, settings, an API, or deployment must update the matching `docs/` page and add a line to `CHANGELOG.md`.
- Write permanent docs in `docs/` following `docs/dev/style-guide.md`. Only keep `.md` files in locations allowed by `scripts/docs-check.sh` (`docs/**`, `.workspace/**`, `.claude/**`, `larament/resources/ai/**`, `turbo_resturant/**`, `README.md`, `CHANGELOG.md`, `AGENTS.md`, `CLAUDE.md`, `label-agent/README.md`, `larament/README.md`).
- Keep all agent drafts, plans, specs, tickets, ADRs, research, prototypes, and handoffs in `.workspace/` (see `.workspace/index.md`), never in the repo root or `docs/`.

## Workflow (`mattpocock/skills`)

- **Domain terminology, test/interface naming, PR language, ADRs** (`domain-modeling`, `tdd`, `pr`) → `.workspace/GLOSSARY.md` and `.workspace/adr/`
- **Specs, issue tickets, wayfinder maps** (`code-review`, planning) → `.workspace/agents/issue-tracker.md`
- **Coding standards & review baseline** (`code-review`, implementation) → `.workspace/CODING_STANDARDS.md`
- **Technical research, spikes, handoffs, prototypes** (`research`) → `.workspace/index.md` *(save research notes in `.workspace/research/`)*
